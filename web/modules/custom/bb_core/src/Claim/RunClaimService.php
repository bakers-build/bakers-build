<?php

declare(strict_types=1);

namespace Drupal\bb_core\Claim;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\bb_core\Conductor\ConductorOwnerAccess;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\RunSubjectInterface;
use Drupal\bb_core\Run\ActiveRuns;

/**
 * Atomic distributed claim of a run's subject, whatever the subject is.
 *
 * The one claim for every kind of subject. Owns the lock, the transaction, the
 * single active run per subject, the lease and the end of runs. Which subjects
 * a conductor may claim is decided by the rules of their kind.
 */
final class RunClaimService {

  public const DEFAULT_LEASE_SECONDS = 300;
  public const MAX_LEASE_SECONDS = 3600;

  /**
   * Constructs a RunClaimService.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service used to set and evaluate lease timestamps.
   * @param \Drupal\Core\Lock\LockBackendInterface $lock
   *   The distributed lock backend used to serialise concurrent claim attempts.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection used to wrap claim logic in a transaction.
   * @param \Drupal\bb_core\Conductor\ConductorOwnerAccess $ownerAccess
   *   Whether the conductor's owner may work in the subject's project.
   * @param \Drupal\bb_core\Run\ActiveRuns $activeRuns
   *   Says which runs are active and which are still open.
   * @param iterable<\Drupal\bb_core\Claim\RunClaimRulesInterface<\Drupal\bb_core\Entity\RunSubjectInterface>> $rules
   *   The rules of every kind of subject, in claim order.
   * @param \Drupal\bb_core\Claim\ProjectChangesInterface|null $changes
   *   Tells what changed since a runner's last claim; absent, every claim
   *   searches everything.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TimeInterface $time,
    private readonly LockBackendInterface $lock,
    private readonly Connection $database,
    private readonly ConductorOwnerAccess $ownerAccess,
    private readonly ActiveRuns $activeRuns,
    private readonly iterable $rules,
    private readonly ?ProjectChangesInterface $changes = NULL,
  ) {
  }

  /**
   * The rules for the subject's kind.
   *
   * @return \Drupal\bb_core\Claim\RunClaimRulesInterface<\Drupal\bb_core\Entity\RunSubjectInterface>
   *   The rules.
   *
   * @throws \Drupal\bb_core\Claim\ClaimConflictException
   *   Thrown when no rules cover the subject's entity type.
   */
  private function rulesFor(RunSubjectInterface $subject): RunClaimRulesInterface {
    foreach ($this->rules as $rules) {
      if ($rules->subjectType() === $subject->getEntityTypeId()) {
        return $rules;
      }
    }
    throw new ClaimConflictException('claim_conflict: no claim rules for ' . $subject->getEntityTypeId() . '.');
  }

  /**
   * Atomically claims a subject for the conductor and returns the new run.
   *
   * Acquires a distributed lock, reloads and re-validates the subject inside a
   * database transaction and creates a BbRun entity with state "claimed".
   *
   * @param \Drupal\bb_core\Entity\RunSubjectInterface $subject
   *   The subject to claim.
   * @param \Drupal\bb_core\Entity\BbConductorInterface $conductor
   *   The conductor requesting the claim.
   * @param int|null $lease_seconds
   *   Requested lease duration in seconds; clamped to MAX_LEASE_SECONDS.
   * @param bool $follows_thread_labels
   *   Whether the conductor's client follows the labels of a thread; one that
   *   does not gets no thread that has some.
   *
   * @return \Drupal\bb_core\Entity\BbRunInterface
   *   The newly created and saved run entity.
   *
   * @throws \Drupal\bb_core\Claim\ClaimConflictException
   *   Thrown when the subject cannot be claimed (concurrent claim, eligibility
   *   check failure, or a state change detected during the transaction).
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  public function claim(RunSubjectInterface $subject, BbConductorInterface $conductor, ?int $lease_seconds = NULL, bool $follows_thread_labels = TRUE): BbRunInterface {
    $lease_seconds = max(1, min($lease_seconds ?? self::DEFAULT_LEASE_SECONDS, self::MAX_LEASE_SECONDS));
    $rules = $this->rulesFor($subject);
    $lock_name = $rules->lockName($subject);
    if (!$this->lock->acquire($lock_name, 10.0)) {
      throw new ClaimConflictException('claim_conflict: ' . $rules->noun() . ' is being claimed concurrently.');
    }

    $transaction = $this->database->startTransaction();
    try {
      $this->lockRow($subject);
      $fresh = $this->reload($subject);
      if ($fresh === NULL) {
        throw new ClaimConflictException('claim_conflict: ' . $rules->noun() . ' vanished.');
      }

      $start_state = $fresh->getRunStartState();
      ConductorActiveGuard::assertActive($conductor);
      $rules->assertEligible($fresh, $conductor, $follows_thread_labels);
      $this->retireSupersededRuns($fresh);
      $extra_lock = $rules->acquireExtraLock($fresh, $conductor);

      $now = $this->time->getRequestTime();
      $run = $this->entityTypeManager->getStorage('bb_run')->create([
        'type' => $fresh->getRunBundle(),
        $fresh->getRunField() => $fresh->id(),
        'conductor_id' => $conductor->id(),
        // Written explicitly from the conductor rather than defaulted from the
        // acting account: a run's visibility must not depend on who happened to
        // hold the session when it was claimed.
        'owner_user_id' => $conductor->get('owner_user_id')->target_id,
        'state' => 'claimed',
        'claim_expires_at' => $now + $lease_seconds,
        'state_at_start' => $start_state,
        'started_at' => $now,
      ]);
      $run->save();
      assert($run instanceof BbRunInterface);
      $rules->runCreated($fresh, $run, $conductor);
      $transaction->commitOrRelease();
      return $run;
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e instanceof ClaimConflictException
        ? $e
        : new ClaimConflictException('claim_conflict: ' . $e->getMessage(), 0, $e);
    }
    finally {
      if (isset($extra_lock)) {
        $this->lock->release($extra_lock);
      }
      $this->lock->release($lock_name);
    }
  }

  /**
   * Locks the subject's row until the transaction ends.
   */
  private function lockRow(RunSubjectInterface $subject): void {
    $id_key = (string) $subject->getEntityType()->getKey('id');
    $select = $this->database->select((string) $subject->getEntityType()->getBaseTable(), 's');
    $select->fields('s', [$id_key]);
    $select->condition($id_key, (string) $subject->id());
    $select->forUpdate();
    $select->execute()->fetchField();
  }

  /**
   * Loads the subject from the database, past the entity cache.
   */
  private function reload(RunSubjectInterface $subject): ?RunSubjectInterface {
    $storage = $this->entityTypeManager->getStorage($subject->getEntityTypeId());
    $storage->resetCache([$subject->id()]);
    $fresh = $storage->load($subject->id());
    return $fresh instanceof RunSubjectInterface ? $fresh : NULL;
  }

  /**
   * Claims the best matching subject for the conductor, or NULL if none.
   *
   * @param \Drupal\bb_core\Entity\BbConductorInterface $conductor
   *   The conductor requesting the next assignment.
   * @param int|null $lease_seconds
   *   Requested lease duration in seconds; clamped to MAX_LEASE_SECONDS.
   *
   * @return \Drupal\bb_core\Entity\BbRunInterface|null
   *   The newly created run entity, or NULL when nothing was claimed.
   */
  public function claimNext(BbConductorInterface $conductor, ?int $lease_seconds = NULL): ?BbRunInterface {
    return $this->claimNextResult($conductor, $lease_seconds)->run;
  }

  /**
   * Claims the next subject and preserves any machine-capacity refusal.
   *
   * Attempts the candidates of every kind in order, skipping those that race
   * away.
   *
   * @param \Drupal\bb_core\Entity\BbConductorInterface $conductor
   *   The conductor requesting the next assignment.
   * @param int|null $lease_seconds
   *   Requested lease duration in seconds.
   * @param string[] $exclude
   *   UUIDs of subjects the conductor holds after a dispatch that cannot heal
   *   by itself; they are not claimed.
   * @param list<string>|null $subject_types
   *   The entity types of the subjects to offer; NULL for every kind.
   * @param bool $follows_thread_labels
   *   Whether the conductor's client follows the labels of a thread; one that
   *   does not gets no thread that has some.
   * @param int|null $last
   *   The number of the runner's last empty answer; only what changed since is
   *   searched. NULL, or a number that is too old, searches everything.
   *
   * @return \Drupal\bb_core\Claim\ClaimNextResult
   *   A run, an observed capacity refusal, or an empty result.
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  public function claimNextResult(BbConductorInterface $conductor, ?int $lease_seconds = NULL, array $exclude = [], ?array $subject_types = NULL, bool $follows_thread_labels = TRUE, ?int $last = NULL): ClaimNextResult {
    if (!(bool) $conductor->get('active')->value) {
      return new ClaimNextResult();
    }
    $project_id = $conductor->get('project_id')->target_id;
    if (!is_numeric($project_id) || !$this->ownerAccess->ownerHasAccess($conductor, (int) $project_id)) {
      return new ClaimNextResult();
    }

    // Before the search, so a change during it is searched next time.
    $newest = $this->changes?->newest();
    $changed = $last === NULL ? NULL : $this->changedSince((int) $project_id, $last);
    if ($changed === []) {
      return new ClaimNextResult(last: $newest);
    }

    // Reap this conductor's claimed-but-never-started zombies up front: any of
    // its runs still `claimed` past their lease is expired here, so it stops
    // blocking its subject, which becomes claimable again — including as a
    // candidate in this very call. No cron: a claimed run carries no work (no
    // transcript), so there is nothing to preserve; the next claim mints a
    // fresh run.
    $this->expireStaleClaims($conductor);

    $candidates = $this->candidates($subject_types, $conductor, (int) $project_id, $exclude, $changed);
    // A full machine gets no number: a place may free up in another project,
    // which the number cannot tell.
    return $this->claimFirst($candidates, $conductor, $lease_seconds, $follows_thread_labels) ?? new ClaimNextResult(last: $newest);
  }

  /**
   * Claims the first candidate that can be claimed.
   *
   * @param iterable<\Drupal\bb_core\Entity\RunSubjectInterface> $candidates
   *   The candidates in claim order.
   * @param \Drupal\bb_core\Entity\BbConductorInterface $conductor
   *   The conductor that claims.
   * @param int|null $lease_seconds
   *   Requested lease duration in seconds.
   * @param bool $follows_thread_labels
   *   Whether the conductor's client follows the labels of a thread.
   *
   * @return \Drupal\bb_core\Claim\ClaimNextResult|null
   *   A run or a capacity refusal, or NULL when nothing is claimable.
   */
  private function claimFirst(iterable $candidates, BbConductorInterface $conductor, ?int $lease_seconds, bool $follows_thread_labels): ?ClaimNextResult {
    $withheld = NULL;
    foreach ($candidates as $candidate) {
      try {
        return new ClaimNextResult(run: $this->claim($candidate, $conductor, $lease_seconds, $follows_thread_labels));
      }
      catch (MachineCapacityException $e) {
        // Keep trying: another candidate may already hold a place or need
        // none.
        $withheld = $e;
      }
      catch (ClaimConflictException) {
        // Candidate raced away or failed a per-conductor dimension.
      }
    }
    return $withheld === NULL ? NULL : new ClaimNextResult(capacity: $withheld);
  }

  /**
   * The candidates of the wanted kinds, each kind searched when it is due.
   *
   * @param list<string>|null $subject_types
   *   The entity types of the subjects to offer; NULL for every kind.
   * @param \Drupal\bb_core\Entity\BbConductorInterface $conductor
   *   The conductor that claims.
   * @param int $project_id
   *   Its project.
   * @param string[] $exclude
   *   UUIDs of subjects to leave out.
   * @param array<string, list<int>>|null $changed
   *   Changed entity ids by entity type, or NULL for a full search.
   *
   * @return \Generator<\Drupal\bb_core\Entity\RunSubjectInterface>
   *   The candidates in claim order.
   */
  private function candidates(?array $subject_types, BbConductorInterface $conductor, int $project_id, array $exclude, ?array $changed): \Generator {
    foreach ($this->rules as $rules) {
      if ($subject_types === NULL || in_array($rules->subjectType(), $subject_types, TRUE)) {
        yield from $rules->candidates($conductor, $project_id, $exclude, $changed);
      }
    }
  }

  /**
   * What changed in a project since a runner's last empty answer.
   *
   * An ended run alone may set its ticket free, or the ticket on the branch of
   * its thread.
   *
   * @return array<string, list<int>>|null
   *   Changed entity ids by entity type, with the tickets and threads of
   *   changed runs; NULL when only a full search can tell.
   */
  private function changedSince(int $project_id, int $last): ?array {
    $changed = $this->changes?->changedSince($project_id, $last);
    if (!isset($changed['bb_run'])) {
      return $changed;
    }
    $runs = $this->database->select('bb_run', 'r')
      ->fields('r', ['ticket_id', 'thread_id'])
      ->condition('id', $changed['bb_run'], 'IN')
      ->execute()
      ->fetchAll();
    if (count($runs) < count($changed['bb_run'])) {
      // A deleted run no longer names what it held back.
      return NULL;
    }
    foreach (['bb_ticket' => 'ticket_id', 'bb_thread' => 'thread_id'] as $type => $field) {
      $changed[$type] = [...$changed[$type] ?? [], ...array_map('intval', array_filter(array_column($runs, $field)))];
    }
    return $changed;
  }

  /**
   * Enforces the single-active-run invariant when claiming.
   *
   * A same-state active run is a genuine concurrent claim and conflicts; the
   * stale (different-state) runs are closed via closeRunsForState().
   *
   * @throws \Drupal\bb_core\Claim\ClaimConflictException
   *   Thrown when an active run for the current state already exists.
   */
  private function retireSupersededRuns(RunSubjectInterface $subject): void {
    $state = $subject->getRunStartState();
    foreach ($this->activeRuns->openRuns($subject) as $run) {
      if ((string) $run->get('state_at_start')->value !== $state) {
        continue;
      }
      // A same-state `claimed` run whose lease has lapsed is a claimed-but-
      // never-started zombie: expire it out of the way (same reaping as
      // expireStaleClaims, applied to a direct claim of a specific subject) so
      // the subject re-claims instead of conflicting.
      if (!$this->activeRuns->isActive($run)) {
        $run->setRunState('expired')->save();
        continue;
      }
      throw new ClaimConflictException('claim_conflict: an active run exists for this state.');
    }
    $this->closeRunsForState($subject);
  }

  /**
   * Expires this conductor's claimed-but-never-started runs past their lease.
   *
   * A run created `claimed` whose agent never started (never → `running`) lets
   * its `claim_expires_at` lapse. Nothing else enforces the lease, so such a
   * run would sit `claimed` forever, blocking its subject via the
   * single-active-run gate. Flipping it to the terminal `expired` state frees
   * the subject; a ticket keeps its place on the machine. Only `claimed` runs
   * are touched — a `running` run is genuinely live; with no lease-renewal path
   * its lease says nothing about liveness.
   *
   * @param \Drupal\bb_core\Entity\BbConductorInterface $conductor
   *   The conductor whose stale claims to reap.
   *
   * @return int
   *   The number of runs terminalised to `expired`.
   */
  public function expireStaleClaims(BbConductorInterface $conductor): int {
    $storage = $this->entityTypeManager->getStorage('bb_run');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('conductor_id', $conductor->id())
      ->condition('state', 'claimed')
      ->execute();
    $count = 0;
    foreach ($storage->loadMultiple($ids) as $run) {
      if (!$run instanceof BbRunInterface) {
        continue;
      }
      // Re-check under the freshly loaded entity: this method holds no lock, so
      // an agent may have transitioned the run `claimed` -> `running` between
      // the query and this load (lease expiry no longer gates `start`). A bare
      // ->save() bypasses the state_machine transition guard, so without this
      // re-check we would clobber a genuinely live `running` run to `expired` —
      // exactly the invariant this fix promises never to break. Mirrors the
      // same guard in retireSupersededRuns().
      if ($run->getRunState() !== 'claimed' || $this->activeRuns->isActive($run)) {
        continue;
      }
      $run->setRunState('expired')->save();
      $count++;
    }
    return $count;
  }

  /**
   * Closes open runs whose start-state no longer matches the subject's state.
   *
   * Fires on claim (via retireSupersededRuns) and on every ticket transition
   * (TicketTransitionSubscriber): the run that executed the PREVIOUS state has
   * finished and is set to `done`. The run's `log` is left
   * untouched — the conductor finalisation tick writes the real transcript
   * once the run is done; there is no "superseded by claim" placeholder.
   *
   * @param \Drupal\bb_core\Entity\RunSubjectInterface $subject
   *   The subject whose current state is the new state.
   *
   * @return list<int>
   *   The ids of the runs retired.
   */
  public function closeRunsForState(RunSubjectInterface $subject): array {
    $state = $subject->getRunStartState();
    $retired = [];
    foreach ($this->activeRuns->openRuns($subject) as $run) {
      if ((string) $run->get('state_at_start')->value === $state) {
        continue;
      }
      $run->setRunState('done')->save();
      $retired[] = (int) $run->id();
    }
    return $retired;
  }

}
