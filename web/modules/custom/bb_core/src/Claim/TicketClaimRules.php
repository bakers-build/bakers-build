<?php

declare(strict_types=1);

namespace Drupal\bb_core\Claim;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Entity\RunSubjectInterface;
use Drupal\bb_core\Workflow\TypeWorkflows;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The claim rules of tickets, with a full server-side eligibility recheck.
 *
 * Eligibility model: a conductor registers per project, optionally narrowing
 * to a list of workflow states it handles. A ticket is claimable when its
 * project matches the conductor, the state is marked `claimable` in the
 * workflow, the ticket is assigned to that conductor, it is not frozen, no
 * blockers are open, and no active run exists. An empty state list means the
 * conductor serves every claimable state in its project.
 *
 * Conductor assignment: a classified ticket MUST be assigned to a conductor
 * (`conductor_id`), and that conductor must be the one claiming. The user
 * assignee (`assignee_user_id`) is human ownership only and does not affect
 * claiming. Unclassified tickets (no workflow) are exempt — any conductor for
 * the project may claim them for qualification.
 *
 * @implements \Drupal\bb_core\Claim\RunClaimRulesInterface<\Drupal\bb_core\Entity\BbTicketInterface>
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
final class TicketClaimRules implements RunClaimRulesInterface {

  private const CANDIDATE_LIMIT = 50;

  /**
   * Constructs a TicketClaimRules.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Lock\LockBackendInterface $lock
   *   The lock backend of the claim, used for the machine lock.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection of the claim, used to store the place.
   * @param \Drupal\bb_core\Claim\FailedRunCircuitBreaker $circuitBreaker
   *   The failed-run re-claim circuit breaker.
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface $dispatcher
   *   Announces a successful claim inside this transaction.
   * @param \Drupal\bb_core\Claim\ClaimProjectGuard $projectGuard
   *   Checks the project and the conductor owner's access to it.
   * @param \Drupal\bb_core\Claim\ThreadBranchHold $threadBranch
   *   Whether an open thread works on the ticket's branch.
   * @param \Drupal\bb_core\Claim\ProjectChangesInterface|null $changes
   *   Learns of a taken place, which no entity hook tells.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LockBackendInterface $lock,
    private readonly Connection $database,
    private readonly FailedRunCircuitBreaker $circuitBreaker,
    private readonly EventDispatcherInterface $dispatcher,
    private readonly ClaimProjectGuard $projectGuard,
    private readonly ThreadBranchHold $threadBranch,
    private readonly ?ProjectChangesInterface $changes = NULL,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function subjectType(): string {
    return 'bb_ticket';
  }

  /**
   * {@inheritdoc}
   */
  public function noun(): string {
    return 'ticket';
  }

  /**
   * {@inheritdoc}
   */
  public function lockName(RunSubjectInterface $subject): string {
    return 'bb_claim:' . $subject->id();
  }

  /**
   * {@inheritdoc}
   *
   * The newest CANDIDATE_LIMIT tickets assigned to the conductor (or
   * unclassified, no workflow yet) and all that hold a place on its machine,
   * by priority, then creation time.
   */
  public function candidates(BbConductorInterface $conductor, int $project_id, array $exclude, ?array $changed = NULL): array {
    $only = $changed === NULL ? NULL : $this->affectedTickets($project_id, $changed);
    if ($only === []) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('bb_ticket');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('project_id', $project_id)
      // Closed tickets are finished and never claimable, but they stay assigned
      // to their conductor forever. Without this filter a lifetime backlog of
      // closed tickets fills the bounded candidate window and starves the open,
      // claimable tickets that were created later (higher id) — claimNext()
      // would then return NULL despite eligible work. Excluding them at the
      // query level keeps the window populated by live candidates only. Runs
      // that still need worktree cleanup use their own done-and-not-cleaned
      // query, so this does not affect finalisation.
      ->condition('closed', 0)
      // Frozen tickets stay assigned but are held out of the dispatch loop
      // until an operator clears the flag. Filter at query level so a backlog
      // of frozen rows cannot fill the bounded candidate window.
      ->condition('frozen', 0)
      // Most-recently-changed first: deterministic ordering that keeps the
      // freshly-active claimable tickets inside the bounded window even if the
      // live (non-closed) set ever exceeds CANDIDATE_LIMIT.
      ->sort('changed', 'DESC')
      ->sort('id', 'DESC');
    if ($exclude !== []) {
      $query->condition('uuid', $exclude, 'NOT IN');
    }
    if ($only !== NULL) {
      $query->condition('id', $only, 'IN');
    }
    // Include classified tickets assigned to this conductor, plus unclassified
    // tickets (no workflow) that any conductor may qualify. A configured state
    // list narrows the classified candidates to those states; an empty list
    // applies no state filter — the conductor serves every claimable state in
    // its project.
    $classified = $query->andConditionGroup()
      ->condition('conductor_id', $conductor->id());
    $states = $conductor->getStates();
    if ($states !== []) {
      $classified->condition('state', $states, 'IN');
    }
    $orEligible = $query->orConditionGroup()
      ->condition($classified)
      ->notExists('workflow');
    $query->condition($orEligible);
    // The tickets that hold a place here come on top of the window: on a full
    // machine nothing else is claimable, and newer waiting tickets would fill
    // it for good.
    $placed = [];
    $machine = $conductor->getMachine();
    if ($machine !== NULL) {
      $placed = (clone $query)->condition('place_machine', $machine->id())->execute();
    }
    $ids = $placed + $query->range(0, self::CANDIDATE_LIMIT)->execute();
    $candidates = array_values(array_filter(
      $storage->loadMultiple($ids),
      static fn ($ticket): bool => $ticket instanceof BbTicketInterface,
    ));
    usort($candidates, self::compareCandidates(...));
    return $candidates;
  }

  /**
   * The changed tickets and those a changed ticket or thread held back.
   *
   * @param int $project_id
   *   The project.
   * @param array<string, list<int>> $changed
   *   Changed entity ids by entity type.
   *
   * @return list<int>
   *   Ticket ids.
   */
  private function affectedTickets(int $project_id, array $changed): array {
    $tickets = $changed['bb_ticket'] ?? [];
    $query = fn (string $field, array $values): array => $this->entityTypeManager->getStorage('bb_ticket')->getQuery()
      ->accessCheck(FALSE)
      ->condition('project_id', $project_id)
      ->condition('closed', 0)
      ->condition($field, $values, 'IN')
      ->execute();
    $blocked = $tickets === [] ? [] : $query('blocked_by', $tickets);
    $branches = $this->threadBranch->branches($changed['bb_thread'] ?? []);
    $held = $branches === [] ? [] : $query('branch_name', $branches);
    return array_values(array_unique(array_map('intval', [...$tickets, ...$blocked, ...$held])));
  }

  /**
   * Compares two candidate tickets: priority asc (null last), created, id.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $a
   *   First candidate.
   * @param \Drupal\bb_core\Entity\BbTicketInterface $b
   *   Second candidate.
   *
   * @return int
   *   Standard comparator result.
   */
  private static function compareCandidates(BbTicketInterface $a, BbTicketInterface $b): int {
    $pa = $a->getPriority();
    $pb = $b->getPriority();
    if ($pa !== $pb) {
      if ($pa === NULL) {
        return 1;
      }
      if ($pb === NULL) {
        return -1;
      }
      return $pa <=> $pb;
    }
    $created = $a->getCreatedTime() <=> $b->getCreatedTime();
    return $created !== 0 ? $created : strcmp($a->getIdentifier(), $b->getIdentifier());
  }

  /**
   * {@inheritdoc}
   *
   * Check order: frozen, claimable state (+ optional per-conductor state list),
   * project match, conductor assignment, owner access, open blockers, an open
   * thread on its branch, breaker.
   */
  public function assertEligible(RunSubjectInterface $subject, BbConductorInterface $conductor, bool $follows_thread_labels): void {
    $this->assertNotFrozen($subject);
    $this->assertClaimableState($subject, $conductor);
    $this->projectGuard->assertProjectMatch($subject, $conductor, $this->noun());
    $this->assertConductorAssignment($subject, $conductor);
    $this->projectGuard->assertOwnerAccess($subject, $conductor);
    if ($subject->hasOpenBlockers()) {
      throw new ClaimConflictException('claim_conflict: ticket has open blockers.');
    }
    if ($this->threadBranch->holds($subject)) {
      throw new ClaimConflictException('claim_conflict: a thread is still open on the ticket\'s branch.');
    }
    $this->circuitBreaker->assertClaimable($subject);
  }

  /**
   * {@inheritdoc}
   *
   * Takes the ticket's place, checks that nobody changed the ticket meanwhile
   * and announces the claim.
   */
  public function runCreated(RunSubjectInterface $subject, BbRunInterface $run, BbConductorInterface $conductor): void {
    $this->takePlace($subject, $conductor);
    $storage = $this->entityTypeManager->getStorage('bb_ticket');
    $storage->resetCache([$subject->id()]);
    $recheck = $storage->load($subject->id());
    if (!$recheck instanceof BbTicketInterface
      || $recheck->getRunStartState() !== (string) $run->get('state_at_start')->value
      || $recheck->hasOpenBlockers()
      || $recheck->isFrozen()) {
      throw new ClaimConflictException('claim_conflict: ticket changed during claim.');
    }
    $this->dispatcher->dispatch(new TicketClaimedEvent($subject, $run, $conductor), TicketClaimedEvent::NAME);
  }

  /**
   * Refuses a ticket an operator has held out of the dispatch loop.
   *
   * @throws \Drupal\bb_core\Claim\ClaimConflictException
   *   Thrown when the ticket's frozen flag is set.
   */
  private function assertNotFrozen(BbTicketInterface $ticket): void {
    if ($ticket->isFrozen()) {
      throw new ClaimConflictException('claim_conflict: ticket is frozen.');
    }
  }

  /**
   * {@inheritdoc}
   *
   * Refuses a new ticket while all places of the machine are taken.
   *
   * The machine's own `max_parallel` bounds the tickets it has taken on,
   * across its conductors, not their runs. A ticket that already holds a place
   * here passes, also above the limit. A machine-scoped lock is held across
   * the count-and-mint so two concurrent claims on the same machine cannot
   * both pass the count. A conductor with no linked machine is unbounded,
   * matching today's behaviour.
   */
  public function acquireExtraLock(RunSubjectInterface $subject, BbConductorInterface $conductor): ?string {
    $machine = $conductor->getMachine();
    if ($machine === NULL) {
      return NULL;
    }
    $lock_name = 'bb_machine:' . $machine->id();
    if (!$this->lock->acquire($lock_name, 10.0)) {
      throw new ClaimConflictException('claim_conflict: machine is being claimed concurrently.');
    }
    if ((int) $subject->get('place_machine')->target_id === (int) $machine->id()) {
      return $lock_name;
    }
    $taken = $machine->getTicketsTaken();
    if ($taken >= $machine->getMaxParallel()) {
      $this->lock->release($lock_name);
      throw new MachineCapacityException($taken, $machine->getMaxParallel());
    }
    return $lock_name;
  }

  /**
   * Gives the ticket its place on the conductor's machine.
   *
   * Written on the column: a ticket save would count as an edit (`changed`,
   * activity, triggers), and BbTicket::preSave() keeps the stored place.
   */
  private function takePlace(BbTicketInterface $ticket, BbConductorInterface $conductor): void {
    $place = $conductor->getMachine()?->id();
    if ((int) $ticket->get('place_machine')->target_id === (int) $place) {
      return;
    }
    $this->database->update('bb_ticket')
      ->fields(['place_machine' => $place])
      ->condition('id', $ticket->id())
      ->execute();
    Cache::invalidateTags([
      ...array_values($ticket->getCacheTagsToInvalidate()),
      ...array_values($ticket->getEntityType()->getListCacheTags()),
    ]);
    $this->changes?->changed('bb_ticket', [(int) $ticket->id()]);
  }

  /**
   * Validates the ticket state is claimable (and handled by the conductor).
   *
   * The workflow's per-state `claimable` flag is the primary state gate. A
   * conductor may optionally narrow itself to a list of states; an empty list
   * means it serves every claimable state in its project.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket to validate.
   * @param \Drupal\bb_core\Entity\BbConductorInterface $conductor
   *   The conductor requesting the claim.
   *
   * @throws \Drupal\bb_core\Claim\ClaimConflictException
   *   Thrown when the state is not claimable, or a non-empty conductor state
   *   list does not include it.
   */
  private function assertClaimableState(BbTicketInterface $ticket, BbConductorInterface $conductor): void {
    // Unclassified ticket (no workflow) is claimable by any conductor for the
    // project — qualification assigns the workflow. No state to check.
    if ($ticket->getWorkflow() === '') {
      return;
    }
    $state = (string) $ticket->get('state')->value;
    if (!TypeWorkflows::isClaimable($ticket->getWorkflow(), $state)) {
      throw new ClaimConflictException('claim_conflict: ticket state is not claimable.');
    }
    $states = $conductor->getStates();
    if ($states !== [] && !in_array($state, $states, TRUE)) {
      throw new ClaimConflictException('claim_conflict: runner does not handle this state.');
    }
  }

  /**
   * Enforces the conductor-assignment rule.
   *
   * A classified ticket is claimable only by the conductor it is explicitly
   * assigned to (`conductor_id`). The user assignee (`assignee_user_id`) is
   * human ownership only and plays no part in claiming. Unclassified tickets
   * (no workflow) are handled by the qualification path and are exempt — any
   * conductor for the project may claim them.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket to validate.
   * @param \Drupal\bb_core\Entity\BbConductorInterface $conductor
   *   The conductor requesting the claim.
   *
   * @throws \Drupal\bb_core\Claim\ClaimConflictException
   *   Thrown when the ticket is assigned to no conductor or another conductor.
   */
  private function assertConductorAssignment(BbTicketInterface $ticket, BbConductorInterface $conductor): void {
    // Unclassified tickets (no workflow) are qualification candidates: any
    // conductor for the project may claim them, so no assignment is required.
    if ($ticket->getWorkflow() === '') {
      return;
    }
    $assigned = $ticket->getConductor();
    if ($assigned === NULL) {
      throw new ClaimConflictException('claim_conflict: ticket is not assigned to any runner.');
    }
    if ((int) $assigned->id() !== (int) $conductor->id()) {
      throw new ClaimConflictException('claim_conflict: ticket is assigned to another runner.');
    }
  }

}
