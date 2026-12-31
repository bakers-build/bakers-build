<?php

declare(strict_types=1);

namespace Drupal\bb_core\Resource;

use Drupal\Component\Uuid\Uuid;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Claim\RunClaimService;
use Drupal\bb_core\Conductor\ConductorRegistrar;
use Drupal\bb_core\Entity\BbThread;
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
   * threads without labels only. One that does not send
   * accepts_thread_worktrees: true would open a thread with its own worktree in
   * the project checkout, so that thread ends instead, also when it has labels
   * the client would ignore. One that does not send accepts_thread_resume: true
   * would open a resumed thread as a new conversation, so that ends too, and
   * one that does not send accepts_thread_context: true would drop the context
   * of a thread that starts. An empty answer names a number in the
   * X-Bakers-Last header; a client that sends it back as `last` has only later
   * changes searched.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The incoming HTTP request carrying conductor attributes.
   *
   * @return \Drupal\jsonapi\ResourceResponse
   *   A 201 run, 200 with refusal metadata, or 204 without a candidate.
   */
  public function process(Request $request): ResourceResponse {
    $attributes = $this->requestAttributes($request);
    $result = $this->runClaim->claimNextResult(
      $this->registrar->callerConductor($this->registrationId($request), $this->currentUser, FALSE),
      $this->leaseSeconds($request),
      $this->excludeTickets($request),
      ($attributes['accepts_threads'] ?? FALSE) === TRUE ? NULL : ['bb_ticket'],
      ($attributes['accepts_thread_labels'] ?? FALSE) === TRUE,
      is_int($attributes['last'] ?? NULL) ? $attributes['last'] : NULL,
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
      return new ResourceResponse(NULL, 204, $result->last === NULL ? [] : ['X-Bakers-Last' => (string) $result->last]);
    }
    $subject = $result->run->getSubject();
    $missing = $subject instanceof BbThread ? $this->missingAbility($subject, $attributes) : NULL;
    if ($missing !== NULL) {
      // Closed too: the runner never learns of this run.
      $result->run->setErrorLog("Error: Update the runner: it is too old to $missing.")
        ->setRunState('failed')
        ->markClosed($request->server->getInt('REQUEST_TIME'))
        ->save();
      return new ResourceResponse(NULL, 204);
    }
    return $this->createJsonapiResponse($this->createIndividualDataFromEntity($result->run), $request, 201);
  }

  /**
   * What the client cannot do for this claimed thread, or NULL.
   *
   * @param \Drupal\bb_core\Entity\BbThread $thread
   *   The thread.
   * @param array<string, mixed> $attributes
   *   The request attributes.
   */
  private function missingAbility(BbThread $thread, array $attributes): ?string {
    if ($thread->getBranchName() !== NULL && !$this->opensWorktreeThread($thread, $attributes)) {
      return 'give a thread its own worktree';
    }
    // A resume sends no context.
    [$attribute, $ability] = $this->isResumed($thread)
      ? ['accepts_thread_resume', 'resume a thread']
      : ['accepts_thread_context', $thread->getContext() === NULL ? NULL : 'start a thread with context'];
    return ($attributes[$attribute] ?? FALSE) === TRUE ? NULL : $ability;
  }

  /**
   * Whether the claimed thread had a run before this one.
   */
  private function isResumed(BbThread $thread): bool {
    return (int) $this->entityTypeManager->getStorage('bb_run')->getQuery()
      ->accessCheck(FALSE)
      ->condition('thread_id', $thread->id())
      ->count()
      ->execute() > 1;
  }

  /**
   * Whether the client gives this thread its worktree and follows its labels.
   *
   * @param \Drupal\bb_core\Entity\BbThread $thread
   *   A thread with its own worktree.
   * @param array<string, mixed> $attributes
   *   The request attributes.
   */
  private function opensWorktreeThread(BbThread $thread, array $attributes): bool {
    return ($attributes['accepts_thread_worktrees'] ?? FALSE) === TRUE
      && ($thread->get('labels')->isEmpty() || ($attributes['accepts_thread_labels'] ?? FALSE) === TRUE);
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
