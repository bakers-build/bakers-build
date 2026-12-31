<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbThread;
use Drupal\bb_core\Entity\ThreadRun;
use Drupal\bb_core\Thread\ThreadLifecycle;
use Drupal\user\UserInterface;

/**
 * Threads on the shared runner of ClaimKernelTestBase.
 */
trait ThreadTestTrait {

  /**
   * The service under test.
   */
  protected function threads(): ThreadLifecycle {
    return $this->container->get('bb_core.thread_lifecycle');
  }

  /**
   * The runner's owner.
   */
  protected function runnerOwner(): UserInterface {
    $owner = $this->conductor->get('owner_user_id')->entity;
    self::assertInstanceOf(UserInterface::class, $owner);
    return $owner;
  }

  /**
   * A started thread that waits for its runner.
   */
  protected function waitingThread(): BbThread {
    $thread = $this->threads()->create($this->runnerOwner(), $this->conductor, 'Ask about the build');
    return $this->threads()->start($thread, $this->runnerOwner());
  }

  /**
   * A started thread with its own worktree that waits for its runner.
   */
  protected function waitingWorktreeThread(): BbThread {
    $thread = $this->threads()->create($this->runnerOwner(), $this->conductor, 'Try it out', NULL, [], TRUE);
    return $this->threads()->start($thread, $this->runnerOwner());
  }

  /**
   * Claims the thread and returns its run.
   */
  protected function claimThread(BbThread $thread): ThreadRun {
    $run = $this->claimService->claim($thread, $this->conductor);
    self::assertInstanceOf(ThreadRun::class, $run);
    return $run;
  }

  /**
   * Ends the thread as its runner does: its run is over and closed.
   */
  protected function endAndClose(ThreadRun $run): void {
    $run->setRunState('done')->save();
    $this->reloadRun($run)->markClosed(1)->save();
  }

  /**
   * Takes the runner's owner out of every team and workspace.
   */
  protected function loseAccess(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('og_membership');
    $storage->delete($storage->loadByProperties(['uid' => $this->runnerOwner()->id()]));
  }

  /**
   * The stored state of the thread.
   */
  protected function threadState(BbThread $thread): string {
    return $this->reloadThread($thread)->getThreadState();
  }

  /**
   * The stored thread.
   */
  protected function reloadThread(BbThread $thread): BbThread {
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_thread')->loadUnchanged($thread->id());
    self::assertInstanceOf(BbThread::class, $stored);
    return $stored;
  }

  /**
   * The stored state of the run.
   */
  protected function runState(BbRunInterface $run): string {
    return $this->reloadRun($run)->getRunState();
  }

}
