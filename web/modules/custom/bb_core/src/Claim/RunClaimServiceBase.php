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
 * Owns the lock, the transaction, the single active run per subject, the lease
 * and the end of runs. Which subjects a conductor may claim is the subclass's
 * rule.
 *
 * @template T of \Drupal\bb_core\Entity\RunSubjectInterface
 */
abstract class RunClaimServiceBase {

  public const DEFAULT_LEASE_SECONDS = 300;
  public const MAX_LEASE_SECONDS = 3600;

  /**
   * Constructs a RunClaimServiceBase.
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
   */
  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly TimeInterface $time,
    protected readonly LockBackendInterface $lock,
    protected readonly Connection $database,
    protected readonly ConductorOwnerAccess $ownerAccess,
    protected readonly ActiveRuns $activeRuns,
  ) {
  }

  /**
   * What a refusal calls the subject, e.g. "ticket".
   */
  abstract protected function noun(): string;

  /**
   * The name of the lock that serialises claims of this subject.
   *
   * @param T $subject
   *   The subject to claim.
   */
  abstract protected function lockName(RunSubjectInterface $subject): string;

  /**
   * The subjects the conductor may try to claim, in claim order.
   *
   * @param \Drupal\bb_core\Entity\BbConductorInterface $conductor
   *   The conductor requesting the next assignment.
   * @param int $project_id
   *   The conductor's project.
   * @param string[] $exclude
   *   UUIDs of subjects to leave out.
   *
   * @return list<T>
   *   The candidates.
   */
  abstract protected function candidates(BbConductorInterface $conductor, int $project_id, array $exclude): array;

  /**
   * Refuses a subject this conductor may not claim.
   *
   * Runs inside the transaction. The conductor is active; whether another run
   * is active is checked afterwards. An implementation has to call
   * assertProjectMatch() and assertOwnerAccess() itself, as their place among
   * its own checks decides which refusal is reported.
   *
   * @param T $subject
   *   The freshly reloaded subject.
   * @param \Drupal\bb_core\Entity\BbConductorInterface $conductor
   *   The conductor requesting the claim.
   *
   * @throws \Drupal\bb_core\Claim\ClaimConflictException
   *   Thrown when any eligibility dimension is not satisfied.
   */
  abstract protected function assertEligible(RunSubjectInterface $subject, BbConductorInterface $conductor): void;

  /**
   * Takes a further lock that is held until the claim has ended.
   *
   * @param T $subject
   *   The freshly reloaded subject.
   * @param \Drupal\bb_core\Entity\BbConductorInterface $conductor
   *   The conductor requesting the claim.
   *
   * @return string|null
   *   The name of the acquired lock, released by the caller, or NULL.
   *
   * @throws \Drupal\bb_core\Claim\ClaimConflictException
   *   Thrown when the lock or what it guards is not available.
   *
   * @SuppressWarnings("PHPMD.UnusedFormalParameter")
   */
  protected function acquireExtraLock(RunSubjectInterface $subject, BbConductorInterface $conductor): ?string {
    return NULL;
  }

  /**
   * Completes the claim inside its transaction; throwing undoes the run.
   *
   * @param T $subject
   *   The subject as it was checked.
   * @param \Drupal\bb_core\Entity\BbRunInterface $run
   *   The saved run.
   * @param \Drupal\bb_core\Entity\BbConductorInterface $conductor
   *   The conductor requesting the claim.
   *
   * @SuppressWarnings("PHPMD.UnusedFormalParameter")
   */
  protected function runCreated(RunSubjectInterface $subject, BbRunInterface $run, BbConductorInterface $conductor): void {
  }

  /**
   * Atomically claims a subject for the conductor and returns the new run.
   *
   * Acquires a distributed lock, reloads and re-validates the subject inside a
   * database transaction and creates a BbRun entity with state "claimed".
   *
   * @param T $subject
   *   The subject to claim.
   * @param \Drupal\bb_core\Entity\BbConductorInterface $conductor
   *   The conductor requesting the claim.
   * @param int|null $lease_seconds
   *   Requested lease duration in seconds; clamped to MAX_LEASE_SECONDS.
   *
   * @return \Drupal\bb_core\Entity\BbRunInterface
   *   The newly created and saved run entity.
   *
   * @throws \Drupal\bb_core\Claim\ClaimConflictException
   *   Thrown when the subject cannot be claimed (concurrent claim, eligibility
   *   check failure, or a state change detected during the transaction).
   */
  public function claim(RunSubjectInterface $subject, BbConductorInterface $conductor, ?int $lease_seconds = NULL): BbRunInterface {
    $lease_seconds = max(1, min($lease_seconds ?? self::DEFAULT_LEASE_SECONDS, self::MAX_LEASE_SECONDS));
    $lock_name = $this->lockName($subject);
    if (!$this->lock->acquire($lock_name, 10.0)) {
      throw new ClaimConflictException('claim_conflict: ' . $this->noun() . ' is being claimed concurrently.');
    }

    $transaction = $this->database->startTransaction();
    try {
      $this->lockRow($subject);
      $fresh = $this->reload($subject);
      if ($fresh === NULL) {
        throw new ClaimConflictException('claim_conflict: ' . $this->noun() . ' vanished.');
      }

      $start_state = $fresh->getRunStartState();
      ConductorActiveGuard::assertActive($conductor);
      $this->assertEligible($fresh, $conductor);
      $this->retireSupersededRuns($fresh);
      $extra_lock = $this->acquireExtraLock($fresh, $conductor);

      $now = $this->time->getRequestTime();
      $run = $this->entityTypeManager->getStorage('bb_run')->create([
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
      $this->runCreated($fresh, $run, $conductor);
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
   *
   * @param T $subject
   *   The subject to reload.
   *
   * @return T|null
   *   The stored subject, or NULL when it is gone.
   */
  protected function reload(RunSubjectInterface $subject): ?RunSubjectInterface {
    $storage = $this->entityTypeManager->getStorage($subject->getEntityTypeId());
    $storage->resetCache([$subject->id()]);
    /** @var T|null $fresh */
    $fresh = $storage->load($subject->id());
    return $fresh;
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
   * Attempts the candidates in order, skipping those that race away.
   *
   * @param \Drupal\bb_core\Entity\BbConductorInterface $conductor
   *   The conductor requesting the next assignment.
   * @param int|null $lease_seconds
   *   Requested lease duration in seconds.
   * @param string[] $exclude
   *   UUIDs of subjects the conductor holds after a dispatch that cannot heal
   *   by itself; they are not claimed.
   *
   * @return \Drupal\bb_core\Claim\ClaimNextResult
   *   A run, an observed capacity refusal, or an empty result.
   */
  public function claimNextResult(BbConductorInterface $conductor, ?int $lease_seconds = NULL, array $exclude = []): ClaimNextResult {
    if (!(bool) $conductor->get('active')->value) {
      return new ClaimNextResult();
    }
    $project_id = $conductor->get('project_id')->target_id;
    if (!is_numeric($project_id) || !$this->ownerAccess->ownerHasAccess($conductor, (int) $project_id)) {
      return new ClaimNextResult();
    }

    // Reap this conductor's claimed-but-never-started zombies up front: any of
    // its runs still `claimed` past their lease is expired here, so it stops
    // blocking its subject, which becomes claimable again — including as a
    // candidate in this very call. No cron: a claimed run carries no work (no
    // transcript), so there is nothing to preserve; the next claim mints a
    // fresh run.
    $this->expireStaleClaims($conductor);

    $withheld = NULL;
    foreach ($this->candidates($conductor, (int) $project_id, $exclude) as $candidate) {
      try {
        return new ClaimNextResult(run: $this->claim($candidate, $conductor, $lease_seconds));
      }
      catch (MachineCapacityException $e) {
        // Keep trying: another candidate may already hold a place.
        $withheld = $e;
      }
      catch (ClaimConflictException) {
        // Candidate raced away or failed a per-conductor dimension.
      }
    }
    return new ClaimNextResult(capacity: $withheld);
  }

  /**
   * Validates that the subject and conductor belong to the same project.
   *
   * @throws \Drupal\bb_core\Claim\ClaimConflictException
   *   Thrown when the projects differ or the subject has no project.
   */
  protected function assertProjectMatch(RunSubjectInterface $subject, BbConductorInterface $conductor): void {
    $subject_project = $subject->getProjectId();
    $conductor_project = $conductor->get('project_id')->target_id;
    if ($subject_project === NULL || !is_numeric($conductor_project)) {
      throw new ClaimConflictException('claim_conflict: ' . $this->noun() . ' or runner has no project.');
    }
    if ($subject_project !== (int) $conductor_project) {
      throw new ClaimConflictException('claim_conflict: runner project mismatch.');
    }
  }

  /**
   * Refuses a conductor whose owner cannot work in the subject's project.
   *
   * @throws \Drupal\bb_core\Claim\ClaimConflictException
   *   Thrown when the owner has no access to the project.
   */
  protected function assertOwnerAccess(RunSubjectInterface $subject, BbConductorInterface $conductor): void {
    if (!$this->ownerAccess->ownerHasAccess($conductor, (int) $subject->getProjectId())) {
      throw new ClaimConflictException('claim_conflict: runner owner has no access to the project.');
    }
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
