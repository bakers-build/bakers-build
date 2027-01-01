<?php

declare(strict_types=1);

namespace Drupal\bb_core\Claim;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_core\Entity\BbThread;
use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * Tells whether a thread still works on a ticket's branch.
 *
 * A ticket created from a thread takes over the thread's branch, which can be
 * checked out only once. So the ticket waits until the thread has ended and
 * its runner has closed its run, which is after it let go of the worktree.
 */
final class ThreadBranchHold {

  public function __construct(private readonly EntityTypeManagerInterface $entityTypeManager) {
  }

  /**
   * Whether an open thread holds the ticket's branch.
   */
  public function holds(BbTicketInterface $ticket): bool {
    $branch = (string) $ticket->get('branch_name')->value;
    if (!str_starts_with($branch, BbThread::BRANCH_PREFIX)) {
      return FALSE;
    }
    foreach ($this->entityTypeManager->getStorage('bb_thread')->loadByProperties([
      'branch_name' => $branch,
      'project_id' => $ticket->getProjectId(),
    ]) as $thread) {
      // Nobody closes the run of a deleted runner.
      if ($thread instanceof BbThread && $thread->getConductor() !== NULL
        && ($thread->getThreadState() !== 'ended' || $this->hasUnclosedRun($thread))) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The branches of these threads, which tickets may wait for.
   *
   * @param list<int> $threads
   *   Thread ids.
   *
   * @return list<string>
   *   Branch names.
   */
  public function branches(array $threads): array {
    $loaded = $threads === [] ? [] : $this->entityTypeManager->getStorage('bb_thread')->loadMultiple($threads);
    return array_values(array_filter(array_map(
      static fn ($thread): ?string => $thread instanceof BbThread ? $thread->getBranchName() : NULL,
      $loaded,
    )));
  }

  /**
   * Whether the runner has yet to close a run of the thread.
   */
  public function hasUnclosedRun(BbThread $thread): bool {
    return $this->entityTypeManager->getStorage('bb_run')->getQuery()
      ->accessCheck(FALSE)
      ->condition('thread_id', $thread->id())
      ->condition('closed', TRUE, '<>')
      ->range(0, 1)
      ->execute() !== [];
  }

}
