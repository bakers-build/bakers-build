<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\bb_core\Thread\ThreadLifecycle;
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
   * The title changes in every state, ticket and context only before the start.
   */
  public function testOwnerUpdatesThread(): void {
    $owner = $this->runnerOwner();
    $ticket = $this->seedAssignedTicket();
    $thread = $this->threads()->create($owner, $this->conductor, 'Ask', NULL, [], TRUE, 'Old');
    $values = function () use ($thread): array {
      $stored = $this->reloadThread($thread);
      return [$stored->label(), $stored->get('ticket_id')->target_id, $stored->getContext()];
    };

    $this->threads()->update($thread, $owner, ['ticket' => $ticket, 'context' => ' New ']);
    self::assertSame(['Ask', $ticket->id(), 'New'], $values());
    $this->threads()->update($thread, $owner, ['ticket' => NULL, 'context' => '']);
    self::assertSame(['Ask', NULL, NULL], $values());

    $moves = [
      'new' => static fn () => NULL,
      'waiting' => fn () => $this->threads()->start($thread, $owner),
      'running' => fn () => $this->claimThread($thread),
      'ended' => fn () => $this->threads()->end($thread, $owner),
    ];
    foreach ($moves as $state => $move) {
      $move();
      $this->threads()->update($thread, $owner, ['title' => " Title $state "]);
      self::assertSame(["Title $state", $state], [$values()[0], $this->threadState($thread)]);
      if ($state !== 'new') {
        foreach ([['ticket' => $ticket], ['ticket' => NULL], ['context' => 'Late']] as $change) {
          self::assertTrue($this->refuses(fn () => $this->threads()->update($thread, $owner, ['title' => 'Other'] + $change)), $state);
        }
        self::assertSame(["Title $state", NULL, NULL], $values());
      }
    }
  }

  /**
   * One invalid value saves nothing, also beside a valid one.
   */
  public function testInvalidUpdateSavesNothing(): void {
    $projects = $this->container->get('entity_type.manager')->getStorage('bb_project');
    $project = $projects->create(['name' => 'other', 'key' => 'OTHER']);
    $project->save();
    $foreign = $this->seedAssignedTicket();
    $foreign->set('conductor_id', NULL)->set('project_id', $project->id())->save();
    $thread = $this->threads()->create($this->runnerOwner(), $this->conductor, 'Ask', context: 'Old');
    foreach ([
      ['title' => ' '],
      ['title' => str_repeat('x', 256)],
      ['title' => 'Valid', 'context' => str_repeat('x', 8001)],
      ['title' => 'Valid', 'ticket' => $foreign],
    ] as $changes) {
      self::assertTrue($this->refuses(fn () => $this->threads()->update($thread, $this->runnerOwner(), $changes)));
      $stored = $this->reloadThread($thread);
      self::assertSame(['Ask', 'Old'], [$stored->label(), $stored->getContext()]);
      self::assertTrue($stored->get('ticket_id')->isEmpty());
    }
  }

  /**
   * An update does not bring back a running state the run's end just replaced.
   */
  public function testUpdateLeavesNoThreadRunningWithoutRun(): void {
    $thread = $this->waitingThread();
    $this->endAndClose($this->claimThread($thread));
    // What an update that read the thread before the run ended would write.
    $this->reloadThread($thread)->set('state', 'running')->save();

    $this->threads()->update($thread, $this->runnerOwner(), ['title' => 'Renamed']);

    self::assertSame(['Renamed', 'ended'], [$this->reloadThread($thread)->label(), $this->threadState($thread)]);
  }

  /**
   * A thread goes with its runs, but only when no agent can be open.
   */
  public function testOwnerDeletesThread(): void {
    $owner = $this->runnerOwner();
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_thread');
    $new = $this->threads()->create($owner, $this->conductor, 'New');
    $this->threads()->delete($new, $owner);
    self::assertNull($storage->loadUnchanged($new->id()));

    $thread = $this->waitingThread();
    $refused = function (string $state) use ($thread, $owner): void {
      self::assertTrue($this->refuses(fn () => $this->threads()->delete($thread, $owner)), $state);
      self::assertSame($state, $this->threadState($thread));
    };
    $refused('waiting');
    $run = $this->claimThread($thread);
    $refused('running');
    $this->threads()->end($thread, $owner);
    $refused('ended');

    $this->reloadRun($run)->markClosed(1)->save();
    $this->threads()->delete($thread, $owner);
    self::assertNull($storage->loadUnchanged($thread->id()));
    self::assertNull($this->container->get('entity_type.manager')->getStorage('bb_run')->loadUnchanged($run->id()));
    // The caller still holds the thread that is gone.
    self::assertTrue($this->refuses(fn () => $this->threads()->delete($thread, $owner)));
    self::assertTrue($this->refuses(fn () => $this->threads()->update($thread, $owner, ['title' => 'Back'])));
  }

  /**
   * Leads, administrators and an owner without access change nothing.
   */
  public function testOnlyTheRunnersOwnerUpdatesAndDeletes(): void {
    $thread = $this->threads()->create($this->runnerOwner(), $this->conductor, 'Ask');
    $admin = User::load(1);
    self::assertInstanceOf(UserInterface::class, $admin);
    $refused = function (UserInterface $account, string $name) use ($thread): void {
      self::assertTrue($this->refuses(fn () => $this->threads()->update($thread, $account, ['title' => 'Theirs'])), $name);
      self::assertTrue($this->refuses(fn () => $this->threads()->delete($thread, $account)), $name);
      self::assertSame('Ask', $this->reloadThread($thread)->label(), $name);
    };
    $refused($this->lead(), 'lead');
    $refused($admin, 'administrator');
    $this->loseAccess();
    $refused($this->runnerOwner(), 'owner without access');
  }

  /**
   * Without a runner only the thread's own owner deletes it.
   *
   * Nobody is left to close its last run, so that does not hold it.
   */
  public function testOwnerDeletesThreadOfDeletedRunner(): void {
    $runner = $this->createConductor($this->runnerOwner(), 'node-gone');
    $thread = $this->threads()->create($this->runnerOwner(), $runner, 'Gone');
    $this->threads()->start($thread, $this->runnerOwner());
    $this->claimService->claim($thread, $runner);
    $runner->delete();
    $admin = User::load(1);
    self::assertInstanceOf(UserInterface::class, $admin);

    self::assertTrue($this->refuses(fn () => $this->threads()->delete($thread, $admin)));
    self::assertTrue($this->refuses(fn () => $this->threads()->update($thread, $this->runnerOwner(), ['title' => 'Other'])));
    self::assertSame('Gone', $this->reloadThread($thread)->label());

    $this->threads()->delete($thread, $this->runnerOwner());
    self::assertNull($this->container->get('entity_type.manager')->getStorage('bb_thread')->loadUnchanged($thread->id()));
  }

  /**
   * While a claim holds the thread, nothing else changes it.
   */
  public function testClaimedThreadIsNeitherUpdatedNorDeleted(): void {
    $thread = $this->threads()->create($this->runnerOwner(), $this->conductor, 'Ask');
    $lock = $this->createStub(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(FALSE);
    $get = $this->container->get(...);
    $threads = new ThreadLifecycle($get('entity_type.manager'), $lock, $get('bb_core.conductor_owner_access'), $get('bb_core.ticket_writer'), $get('bb_core.thread_branch_hold'));

    self::assertTrue($this->refuses(fn () => $threads->update($thread, $this->runnerOwner(), ['title' => 'Other'])));
    self::assertTrue($this->refuses(fn () => $threads->delete($thread, $this->runnerOwner())));
    self::assertSame('Ask', $this->reloadThread($thread)->label());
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
