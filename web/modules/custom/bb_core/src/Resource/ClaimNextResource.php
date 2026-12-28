<?php

declare(strict_types=1);

namespace Drupal\bb_core\Resource;

use Drupal\Component\Uuid\Uuid;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Claim\RunClaimService;
use Drupal\bb_core\Conductor\ConductorRegistrar;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\jsonapi\JsonApiResource\JsonApiDocumentTopLevel;
use Drupal\jsonapi\JsonApiResource\LinkCollection;
use Drupal\jsonapi\JsonApiResource\NullIncludedData;
use Drupal\jsonapi\JsonApiResource\ResourceObjectData;
use Drupal\jsonapi\ResourceResponse;
use Drupal\jsonapi_resources\Resource\EntityResourceBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Claims the next best matching thread or ticket for the current conductor.
 */
final class ClaimNextResource extends EntityResourceBase implements ContainerInjectionInterface {

  use ConductorRequestTrait;

  /**
   * Constructs a ClaimNextResource.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user account.
   * @param \Drupal\bb_core\Claim\RunClaimService $runClaim
   *   The claim service used to select and claim the next ticket.
   * @param \Drupal\bb_core\Conductor\ConductorRegistrar $registrar
   *   Resolves the caller's runner; the claim answers an inactive one itself.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    private readonly AccountInterface $currentUser,
    private readonly RunClaimService $runClaim,
    private readonly ConductorRegistrar $registrar,
  ) {
    $this->entityTypeManager = $entity_type_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('current_user'),
      $container->get('bb_core.run_claim'),
      $container->get('bb_core.conductor_registrar'),
    );
  }

  /**
   * Handles the claim-next POST request.
   *
   * Selects the runner's next waiting thread, else the highest-priority
   * dispatchable ticket, and creates a run entity. Returns 204 No Content when
   * the queue is empty. A client that does not send accepts_threads: true
   * cannot open a thread, so it gets tickets only. One that does not send
   * accepts_thread_labels: true would ignore a thread's labels, so it gets
   * threads without labels only.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The incoming HTTP request carrying conductor attributes.
   *
   * @return \Drupal\jsonapi\ResourceResponse
   *   A 201 run, 200 with refusal metadata, or 204 without a candidate.
   */
  public function process(Request $request): ResourceResponse {
    $conductor = $this->registrar->callerConductor($this->registrationId($request), $this->currentUser, FALSE);
    $attributes = $this->requestAttributes($request);
    $exclude = $this->excludeTickets($request);
    if (($attributes['accepts_thread_labels'] ?? FALSE) !== TRUE) {
      $exclude = [...$exclude, ...$this->labelledThreads($conductor)];
    }
    $result = $this->runClaim->claimNextResult(
      $conductor,
      $this->leaseSeconds($request),
      $exclude,
      ($attributes['accepts_threads'] ?? FALSE) === TRUE ? NULL : ['bb_ticket'],
    );
    if ($result->capacity !== NULL) {
      return new ResourceResponse(new JsonApiDocumentTopLevel(
        new ResourceObjectData([], 1),
        new NullIncludedData(),
        new LinkCollection([]),
        [
          'claim' => [
            'reason' => 'machine_capacity',
            'occupancy' => $result->capacity->occupancy,
            'capacity' => $result->capacity->capacity,
            // Running leases are not liveness evidence or a release deadline.
            'retry_at' => NULL,
          ],
        ],
      ), 200);
    }
    if ($result->run === NULL) {
      return new ResourceResponse(NULL, 204);
    }
    return $this->createJsonapiResponse($this->createIndividualDataFromEntity($result->run), $request, 201);
  }

  /**
   * The runner's waiting threads that have labels.
   *
   * @return list<string>
   *   Their UUIDs.
   */
  private function labelledThreads(BbConductorInterface $conductor): array {
    $storage = $this->entityTypeManager->getStorage('bb_thread');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('conductor_id', $conductor->id())
      ->condition('state', 'waiting')
      ->exists('labels')
      ->execute();
    return array_values(array_map(static fn (EntityInterface $thread): string => (string) $thread->uuid(), $storage->loadMultiple($ids)));
  }

  /**
   * Reads the optional exclude_tickets attribute: ticket and thread UUIDs.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The incoming HTTP request.
   *
   * @return string[]
   *   The UUIDs not to claim; empty when the attribute is absent.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException
   *   When the attribute is not a list of UUIDs.
   */
  private function excludeTickets(Request $request): array {
    $exclude = $this->requestAttributes($request)['exclude_tickets'] ?? [];
    if (!is_array($exclude) || !array_is_list($exclude)) {
      throw new UnprocessableEntityHttpException('exclude_tickets must be a list of ticket and thread UUIDs.');
    }
    foreach ($exclude as $uuid) {
      if (!is_string($uuid) || !Uuid::isValid($uuid)) {
        throw new UnprocessableEntityHttpException('exclude_tickets must be a list of ticket and thread UUIDs.');
      }
    }
    return $exclude;
  }

}
