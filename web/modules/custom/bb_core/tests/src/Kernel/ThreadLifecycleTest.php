<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Who moves a thread, and through which states.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ThreadLifecycleTest extends ClaimKernelTestBase {

  use ThreadTestTrait;

  /**
   * A thread starts once; ended, it does not start again.
   */
  public function testThreadGoesThroughItsStates(): void {
    $owner = $this->runnerOwner();
    $ticket = $this->seedAssignedTicket();
    $thread = $this->threads()->create($owner, $this->conductor, 'Ask about the build', $ticket);

    self::assertSame('new', $this->threadState($thread));
    self::assertSame($this->conductor->get('project_id')->target_id, $thread->get('project_id')->target_id);
    self::assertSame($ticket->id(), $thread->get('ticket_id')->target_id);
    self::assertSame($owner->id(), $thread->get('owner_user_id')->target_id);

    $this->threads()->start($thread, $owner);
    self::assertSame('waiting', $this->threadState($thread));
    $run = $this->claimThread($thread);
    self::assertSame('running', $this->threadState($thread));

    $this->threads()->end($thread, $owner);
    self::assertSame('ended', $this->threadState($thread));
    self::assertSame('cancelled', $this->runState($run));

    self::assertTrue($this->refuses(fn () => $this->threads()->start($thread, $owner)));
    self::assertSame('ended', $this->threadState($thread));
  }

  /**
   * A run that is over ends its thread, however it ended.
   */
  #[DataProvider('finalRunStates')]
  public function testEndOfTheRunEndsTheThread(string $state): void {
    $thread = $this->waitingThread();
    $run = $this->claimThread($thread);

    $run->setRunState('running')->save();
    self::assertSame('running', $this->threadState($thread));
    $run->setRunState($state)->save();

    self::assertSame('ended', $this->threadState($thread));
  }

  /**
   * How a run ends.
   *
   * @return iterable<string, array{string}>
   *   The final run state.
   */
  public static function finalRunStates(): iterable {
    foreach (['done', 'failed', 'expired', 'cancelled'] as $state) {
      yield $state => [$state];
    }
  }

  /**
   * An ended thread is resumed as often as its owner likes.
   */
  public function testOwnerResumesAnEndedThread(): void {
    $thread = $this->waitingThread();
    foreach ([1, 2] as $time) {
      $this->endAndClose($this->claimThread($thread));
      self::assertSame('ended', $this->threadState($thread), "end $time");
      $this->threads()->resume($thread, $this->runnerOwner());
      self::assertSame('waiting', $this->threadState($thread), "resume $time");
    }
  }

  /**
   * Without a run of its own the runner could not tell a resume from a start.
   */
  public function testThreadThatNeverRanIsNotResumed(): void {
    $thread = $this->waitingThread();
    $this->threads()->end($thread, $this->runnerOwner());

    self::assertTrue($this->refuses(fn () => $this->threads()->resume($thread, $this->runnerOwner())));
    self::assertSame('ended', $this->threadState($thread));
  }

  /**
   * Until its runner closed every run, the old agent may still be open.
   */
  public function testThreadWithAnUnclosedRunIsNotResumed(): void {
    $thread = $this->waitingThread();
    $run = $this->claimThread($thread);
    $this->threads()->end($thread, $this->runnerOwner());

    self::assertTrue($this->refuses(fn () => $this->threads()->resume($thread, $this->runnerOwner())));
    self::assertSame('ended', $this->threadState($thread));

    $this->reloadRun($run)->markClosed(1)->save();
    $this->threads()->resume($thread, $this->runnerOwner());
    self::assertSame('waiting', $this->threadState($thread));
  }

  /**
   * A ticket that took over the branch keeps it, also once it is closed.
   */
  public function testThreadWhoseBranchTicketTookIsNotResumed(): void {
    $thread = $this->waitingWorktreeThread();
    $this->endAndClose($this->claimThread($thread));
    $ticket = $this->seedAssignedTicket();
    $ticket->set('branch_name', $thread->getBranchName())->save();

    self::assertTrue($this->refuses(fn () => $this->threads()->resume($thread, $this->runnerOwner())));
    self::assertSame('ended', $this->threadState($thread));

    $ticket->set('branch_name', 'feat/other')->save();
    $this->threads()->resume($thread, $this->runnerOwner());
    self::assertSame('waiting', $this->threadState($thread));
  }

  /**
   * Each state admits only its own moves; end works from all but ended.
   */
  public function testOtherMovesAreRefused(): void {
    $allowed = [
      'new' => ['start', 'end'],
      'waiting' => ['end'],
      'running' => ['end'],
      'ended' => ['resume'],
    ];
    foreach ($allowed as $state => $moves) {
      foreach (['start', 'end', 'resume'] as $move) {
        $thread = $this->waitingThread();
        $this->endAndClose($this->claimThread($thread));
        $thread = $this->reloadThread($thread);
        $thread->set('state', $state)->save();
        $refused = $this->refuses(fn () => $this->threads()->{$move}($thread, $this->runnerOwner()));
        self::assertSame(!in_array($move, $moves, TRUE), $refused, "$move from $state");
        if ($refused) {
          self::assertSame($state, $this->threadState($thread), "$move from $state");
        }
      }
    }
  }

  /**
   * Leads and administrators are refused, also where others may assign.
   */
  public function testOnlyTheRunnersOwnerMovesThreads(): void {
    self::assertSame('allow', $this->conductor->getEffectiveAssignment()['value']);
    $thread = $this->waitingThread();
    $this->endAndClose($this->claimThread($thread));
    $thread = $this->reloadThread($thread);
    $admin = User::load(1);
    self::assertInstanceOf(UserInterface::class, $admin);
    foreach (['lead' => $this->lead(), 'admin' => $admin] as $name => $account) {
      self::assertTrue($this->refuses(fn () => $this->threads()->create($account, $this->conductor, 'theirs')), "$name create");
      foreach (['new' => 'start', 'running' => 'end', 'ended' => 'resume'] as $state => $move) {
        $thread->set('state', $state)->save();
        self::assertTrue($this->refuses(fn () => $this->threads()->{$move}($thread, $account)), "$name $move");
        self::assertSame($state, $this->threadState($thread), "$name $move");
      }
    }
  }

  /**
   * An owner without access to the project is refused.
   */
  public function testOwnerWithoutProjectAccessIsRefused(): void {
    $threads = [];
    foreach (['start' => 'new', 'end' => 'running', 'resume' => 'ended'] as $move => $state) {
      $thread = $this->waitingThread();
      $this->endAndClose($this->claimThread($thread));
      $threads[$move] = $this->reloadThread($thread);
      $threads[$move]->set('state', $state)->save();
    }
    $this->loseAccess();

    self::assertTrue($this->refuses(fn () => $this->threads()->create($this->runnerOwner(), $this->conductor, 'more')));
    foreach ($threads as $move => $thread) {
      $state = $thread->getThreadState();
      self::assertTrue($this->refuses(fn () => $this->threads()->{$move}($thread, $this->runnerOwner())), $move);
      self::assertSame($state, $this->threadState($thread), $move);
    }
  }

  /**
   * A blank title and a ticket of another project are refused.
   */
  public function testInvalidThreadIsRefused(): void {
    $etm = $this->container->get('entity_type.manager');
    $project = $etm->getStorage('bb_project')->create(['name' => 'other', 'key' => 'OTHER']);
    $project->save();
    $ticket = $this->seedAssignedTicket();
    $ticket->set('conductor_id', NULL)->set('project_id', $project->id())->save();

    self::assertTrue($this->refuses(fn () => $this->threads()->create($this->runnerOwner(), $this->conductor, ' ')));
    self::assertTrue($this->refuses(fn () => $this->threads()->create($this->runnerOwner(), $this->conductor, 'title', $ticket)));
    self::assertSame([], $etm->getStorage('bb_thread')->loadMultiple());
  }

  /**
   * The start context counts characters, not bytes, and is optional.
   */
  public function testContextIsKeptUpToItsLimit(): void {
    $create = fn (string $context) => $this->threads()->create($this->runnerOwner(), $this->conductor, 'Ask', context: $context);
    $longest = str_repeat('ä', 8000);

    self::assertSame($longest, $this->reloadThread($create($longest))->getContext());
    self::assertSame("Settled:\n- a", $this->reloadThread($create("  Settled:\n- a\n"))->getContext());
    self::assertNull($this->reloadThread($create(" \n"))->getContext());
    self::assertTrue($this->refuses(fn () => $create($longest . 'ä')));
    self::assertCount(3, $this->container->get('entity_type.manager')->getStorage('bb_thread')->loadMultiple());
  }

  /**
   * Whether the call is refused.
   *
   * @param callable(): mixed $call
   *   The call.
   */
  private function refuses(callable $call): bool {
    try {
      $call();
      return FALSE;
    }
    catch (\InvalidArgumentException) {
      return TRUE;
    }
  }

  /**
   * A workspace lead with every site-wide right on runners and runs.
   */
  private function lead(): UserInterface {
    Role::create(['id' => 'lead', 'label' => 'lead'])
      ->grantPermission('administer bakers')->grantPermission('register bakers conductor')->save();
    $lead = User::create(['name' => 'north-lead', 'status' => 1, 'roles' => ['lead']]);
    $lead->save();
    return $lead;
  }

}
