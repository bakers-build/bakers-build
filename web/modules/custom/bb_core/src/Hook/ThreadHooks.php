<?php

declare(strict_types=1);

namespace Drupal\bb_core\Hook;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\bb_core\Claim\ThreadClaimRules;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbTerm;
use Drupal\bb_core\Entity\BbThread;
use Drupal\bb_core\Entity\ThreadRun;
use Drupal\bb_core\Run\ActiveRuns;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Ends a thread with its open run, or when it loses a label before it runs.
 */
final class ThreadHooks {

  /**
   * Whether a thread that ends is ending its runs now.
   */
  private bool $ending = FALSE;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ActiveRuns $activeRuns,
    #[Autowire(service: 'lock')]
    private readonly LockBackendInterface $lock,
  ) {
  }

  /**
   * A run that finished, failed, expired or was cancelled ends its thread.
   */
  #[Hook('bb_run_update')]
  public function runUpdate(BbRunInterface $run): void {
    $original = $run->getOriginal();
    if ($this->ending || !$run instanceof ThreadRun || !$original instanceof BbRunInterface
      || !in_array($original->getRunState(), BbRunInterface::ACTIVE_STATES, TRUE)
      || in_array($run->getRunState(), BbRunInterface::ACTIVE_STATES, TRUE)) {
      return;
    }
    $thread = $this->entityTypeManager->getStorage('bb_thread')->loadUnchanged((int) $run->get('thread_id')->target_id);
    if ($thread instanceof BbThread && $thread->getThreadState() === 'running') {
      $thread->applyMove('end');
      $thread->save();
    }
  }

  /**
   * A thread that ends, also with its runner, ends its open run.
   *
   * Before the thread is written: a run that finishes writes run, then thread,
   * and the opposite order here could deadlock with it.
   */
  #[Hook('bb_thread_presave')]
  public function threadPresave(BbThread $thread): void {
    if ($thread->isNew() || $thread->getThreadState() !== 'ended') {
      return;
    }
    $this->ending = TRUE;
    try {
      foreach ($this->activeRuns->openRuns($thread) as $run) {
        $run->setRunState('cancelled')->save();
      }
    }
    finally {
      $this->ending = FALSE;
    }
  }

  /**
   * A started thread ends when one of its labels is renamed or deleted.
   *
   * The label may choose its agent or runtime, and the runner reads the names
   * only between the claim and the start of the run.
   */
  #[Hook('bb_term_update')]
  #[Hook('bb_term_predelete')]
  public function labelChanged(BbTerm $label): void {
    $original = $label->getOriginal();
    if ($label->bundle() !== 'label' || ($original instanceof BbTerm && $original->label() === $label->label())) {
      return;
    }
    $this->endThreadsWithLabel((int) $label->id());
  }

  /**
   * Ends the started threads whose runner may still have to read this label.
   */
  public function endThreadsWithLabel(int $label_id): void {
    $storage = $this->entityTypeManager->getStorage('bb_thread');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('labels', $label_id)
      ->condition('state', ['waiting', 'running'], 'IN')
      ->execute();
    foreach ($storage->loadMultiple($ids) as $thread) {
      assert($thread instanceof BbThread);
      $this->endUnlessStarted($thread);
    }
  }

  /**
   * Ends a thread whose runner may still have to read its labels.
   */
  private function endUnlessStarted(BbThread $thread): void {
    // The lock of the claim, so no runner takes the thread meanwhile.
    $lock_name = ThreadClaimRules::lock($thread);
    if (!$this->lock->acquire($lock_name, 10.0) && ($this->lock->wait($lock_name, 10) || !$this->lock->acquire($lock_name, 10.0))) {
      throw new EntityStorageException(sprintf('Thread %s is being claimed. Try again.', $thread->uuid()));
    }
    try {
      $stored = $this->entityTypeManager->getStorage('bb_thread')->loadUnchanged($thread->id());
      if ($stored instanceof BbThread && ($stored->getThreadState() === 'waiting' || $this->isClaimed($stored))) {
        $stored->applyMove('end');
        $stored->save();
      }
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Whether the thread has a run that did not start yet.
   */
  private function isClaimed(BbThread $thread): bool {
    return array_any($this->activeRuns->openRuns($thread), static fn (BbRunInterface $run): bool => $run->getRunState() === 'claimed');
  }

}
