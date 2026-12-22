<?php

declare(strict_types=1);

namespace Drupal\bb_core\Resource;

use Drupal\Component\Uuid\Uuid;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Claim\TicketClaimService;
use Drupal\bb_core\Conductor\ConductorRegistrar;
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
 * Claims the next best matching ticket for the current conductor.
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
   * @param \Drupal\bb_core\Claim\TicketClaimService $ticketClaim
   *   The ticket claim service used to select and claim the next ticket.
   * @param \Drupal\bb_core\Conductor\ConductorRegistrar $registrar
   *   Resolves the caller's runner; the claim answers an inactive one itself.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    private readonly AccountInterface $currentUser,
    private readonly TicketClaimService $ticketClaim,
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
      $container->get('bb_core.ticket_claim'),
      $container->get('bb_core.conductor_registrar'),
    );
  }

  /**
   * Handles the claim-next POST request.
   *
   * Selects the highest-priority dispatchable ticket for the resolved conductor
   * and creates a run entity. Returns 204 No Content when the queue is empty.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The incoming HTTP request carrying conductor attributes.
   *
   * @return \Drupal\jsonapi\ResourceResponse
   *   A 201 run, 200 with refusal metadata, or 204 without a candidate.
   */
  public function process(Request $request): ResourceResponse {
    $result = $this->ticketClaim->claimNextResult(
      $this->registrar->callerConductor($this->registrationId($request), $this->currentUser, FALSE),
      $this->leaseSeconds($request),
      $this->excludeTickets($request),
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
   * Reads the optional exclude_tickets attribute: a list of ticket UUIDs.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The incoming HTTP request.
   *
   * @return string[]
   *   The ticket UUIDs not to claim; empty when the attribute is absent.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException
   *   When the attribute is not a list of UUIDs.
   */
  private function excludeTickets(Request $request): array {
    $exclude = $this->requestAttributes($request)['exclude_tickets'] ?? [];
    if (!is_array($exclude) || !array_is_list($exclude)) {
      throw new UnprocessableEntityHttpException('exclude_tickets must be a list of ticket UUIDs.');
    }
    foreach ($exclude as $uuid) {
      if (!is_string($uuid) || !Uuid::isValid($uuid)) {
        throw new UnprocessableEntityHttpException('exclude_tickets must be a list of ticket UUIDs.');
      }
    }
    return $exclude;
  }

}
