<?php

declare(strict_types=1);

namespace Drupal\bb_core\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbThread;
use Drupal\bb_core\Entity\ThreadRun;
use Drupal\bb_core\Run\ActiveRuns;

/**
 * Keeps a thread and its open run in step, whoever ends one of them.
 */
final class ThreadHooks {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ActiveRuns $activeRuns,
  ) {
  }

  /**
   * A run that finished, failed, expired or was cancelled ends its thread.
   */
  #[Hook('bb_run_update')]
  public function runUpdate(BbRunInterface $run): void {
    $original = $run->getOriginal();
    if (!$run instanceof ThreadRun || !$original instanceof BbRunInterface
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
   * A thread that ended, also with its runner, ends its open run.
   */
  #[Hook('bb_thread_update')]
  public function threadUpdate(BbThread $thread): void {
    if ($thread->getThreadState() !== 'ended') {
      return;
    }
    foreach ($this->activeRuns->openRuns($thread) as $run) {
      $run->setRunState('cancelled')->save();
    }
  }

}
