<?php

declare(strict_types=1);

namespace Drupal\bb_core\Claim;

use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\RunSubjectInterface;

/**
 * The claim rules of one kind of run subject.
 *
 * RunClaimService makes every claim and asks the rules of the subject's kind.
 * It collects them by the service tag `bb_core.run_claim_rules`.
 *
 * @template T of \Drupal\bb_core\Entity\RunSubjectInterface
 */
interface RunClaimRulesInterface {

  /**
   * The entity type of the subjects these rules are for.
   */
  public function subjectType(): string;

  /**
   * What a refusal calls the subject, e.g. "ticket".
   */
  public function noun(): string;

  /**
   * The name of the lock that serialises claims of this subject.
   *
   * @param T $subject
   *   The subject to claim.
   */
  public function lockName(RunSubjectInterface $subject): string;

  /**
   * The subjects the conductor may try to claim, in claim order.
   *
   * @param \Drupal\bb_core\Entity\BbConductorInterface $conductor
   *   The conductor requesting the next assignment.
   * @param int $project_id
   *   The conductor's project.
   * @param string[] $exclude
   *   UUIDs of subjects to leave out.
   * @param array<string, list<int>>|null $changed
   *   Only subjects that these changed entities, ids by entity type, may have
   *   made claimable; NULL for every subject.
   *
   * @return list<T>
   *   The candidates.
   */
  public function candidates(BbConductorInterface $conductor, int $project_id, array $exclude, ?array $changed = NULL): array;

  /**
   * Refuses a subject this conductor may not claim.
   *
   * Runs inside the transaction. The conductor is active; whether another run
   * is active is checked afterwards. An implementation has to call both checks
   * of ClaimProjectGuard itself, as their place among its own checks decides
   * which refusal is reported.
   *
   * @param T $subject
   *   The freshly reloaded subject.
   * @param \Drupal\bb_core\Entity\BbConductorInterface $conductor
   *   The conductor requesting the claim.
   * @param bool $follows_thread_labels
   *   Whether the conductor's client follows the labels of a thread.
   *
   * @throws \Drupal\bb_core\Claim\ClaimConflictException
   *   Thrown when any eligibility dimension is not satisfied.
   */
  public function assertEligible(RunSubjectInterface $subject, BbConductorInterface $conductor, bool $follows_thread_labels): void;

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
   */
  public function acquireExtraLock(RunSubjectInterface $subject, BbConductorInterface $conductor): ?string;

  /**
   * Completes the claim inside its transaction; throwing undoes the run.
   *
   * @param T $subject
   *   The subject as it was checked.
   * @param \Drupal\bb_core\Entity\BbRunInterface $run
   *   The saved run.
   * @param \Drupal\bb_core\Entity\BbConductorInterface $conductor
   *   The conductor requesting the claim.
   */
  public function runCreated(RunSubjectInterface $subject, BbRunInterface $run, BbConductorInterface $conductor): void;

}
