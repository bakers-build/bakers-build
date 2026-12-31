<?php

declare(strict_types=1);

namespace Drupal\bb_core\Claim;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbThread;
use Drupal\bb_core\Entity\RunSubjectInterface;

/**
 * The claim rules of threads: a waiting thread goes to its own runner.
 *
 * Someone waits for the answer, so threads come before tickets (the service
 * tag's priority), need no place on the machine and take none.
 *
 * @implements \Drupal\bb_core\Claim\RunClaimRulesInterface<\Drupal\bb_core\Entity\BbThread>
 */
final class ThreadClaimRules implements RunClaimRulesInterface {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ClaimProjectGuard $projectGuard,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function subjectType(): string {
    return 'bb_thread';
  }

  /**
   * {@inheritdoc}
   */
  public function noun(): string {
    return 'thread';
  }

  /**
   * The lock that serialises claims and moves of a thread.
   */
  public static function lock(BbThread $thread): string {
    return 'bb_claim_thread:' . $thread->id();
  }

  /**
   * {@inheritdoc}
   */
  public function lockName(RunSubjectInterface $subject): string {
    return self::lock($subject);
  }

  /**
   * {@inheritdoc}
   *
   * The runner's waiting threads, oldest first.
   */
  public function candidates(BbConductorInterface $conductor, int $project_id, array $exclude, ?array $changed = NULL): array {
    if ($changed !== NULL && empty($changed['bb_thread'])) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('bb_thread');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('project_id', $project_id)
      ->condition('conductor_id', $conductor->id())
      ->condition('state', 'waiting')
      ->sort('id');
    if ($exclude !== []) {
      $query->condition('uuid', $exclude, 'NOT IN');
    }
    if ($changed !== NULL) {
      $query->condition('id', $changed['bb_thread'], 'IN');
    }
    return array_values(array_filter(
      $storage->loadMultiple($query->execute()),
      static fn ($thread): bool => $thread instanceof BbThread,
    ));
  }

  /**
   * {@inheritdoc}
   */
  public function assertEligible(RunSubjectInterface $subject, BbConductorInterface $conductor, bool $follows_thread_labels): void {
    $this->projectGuard->assertProjectMatch($subject, $conductor, $this->noun());
    if ($subject->getConductor()?->id() !== $conductor->id()) {
      throw new ClaimConflictException('claim_conflict: thread belongs to another runner.');
    }
    if ($subject->getThreadState() !== 'waiting') {
      throw new ClaimConflictException('claim_conflict: thread does not wait for its runner.');
    }
    // One with its own worktree is ended by the endpoint, with the reason.
    if (!$follows_thread_labels && $subject->getBranchName() === NULL && !$subject->get('labels')->isEmpty()) {
      throw new ClaimConflictException('claim_conflict: the runner would ignore the labels of the thread.');
    }
    $this->projectGuard->assertOwnerAccess($subject, $conductor);
  }

  /**
   * {@inheritdoc}
   */
  public function acquireExtraLock(RunSubjectInterface $subject, BbConductorInterface $conductor): ?string {
    return NULL;
  }

  /**
   * {@inheritdoc}
   *
   * The claim holds the thread's lock, so its state is still the checked one.
   */
  public function runCreated(RunSubjectInterface $subject, BbRunInterface $run, BbConductorInterface $conductor): void {
    $subject->applyMove('claim');
    $subject->save();
  }

}
