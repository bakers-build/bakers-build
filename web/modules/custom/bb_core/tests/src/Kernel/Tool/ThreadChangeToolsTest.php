<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\bb_core\Entity\ThreadRun;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Covers bakers_thread_update and bakers_thread_delete.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ThreadChangeToolsTest extends ThreadToolTestBase {

  /**
   * Fields left out stay; an empty ticket or context is cleared.
   */
  public function testOwnerUpdatesThread(): void {
    $ticket = $this->ticket('TH-1')->getIdentifier();
    $thread = $this->thread('Ask');
    $update = function (array $values) use ($thread): array {
      $out = $this->outputs($this->runTool('bakers_thread_update', ['thread' => $thread->uuid()] + $values));
      return [$out['title'], $out['state'], $out['ticket'], $out['context']];
    };

    self::assertSame(['Ask', 'new', $ticket, 'Settled: a'], $update(['ticket' => $ticket, 'context' => 'Settled: a']));
    self::assertSame(['Renamed', 'new', $ticket, 'Settled: a'], $update(['title' => 'Renamed']));
    self::assertSame(['Renamed', 'new', NULL, NULL], $update(['ticket' => '', 'context' => '']));

    $this->assertFailure($this->runTool('bakers_thread_update', ['thread' => $thread->uuid(), 'title' => ' ']), 'needs a title');
  }

  /**
   * Once started, a thread keeps ticket and context.
   */
  public function testStartedThreadTakesOnlyTitle(): void {
    $thread = $this->thread('Ask', 'ended');
    foreach ([['context' => 'Late'], ['ticket' => ''], ['title' => 'Other', 'context' => '']] as $values) {
      $this->assertFailure($this->runTool('bakers_thread_update', ['thread' => $thread->uuid()] + $values), 'Only a new thread');
    }
    $renamed = $this->runTool('bakers_thread_update', ['thread' => $thread->uuid(), 'title' => 'Renamed']);
    self::assertSame('Renamed', $this->outputs($renamed)['title']);
  }

  /**
   * The result says where the worktree is that stays on the machine.
   */
  public function testDeleteNamesKeptWorktree(): void {
    $thread = $this->thread('Build', 'ended');
    $thread->set('branch_name', 'thread/0123456789ab')->save();
    $run = ThreadRun::create([
      'type' => 'thread',
      'thread_id' => $thread->id(),
      'conductor_id' => $this->runner->id(),
      'state' => 'done',
      'worktree_path' => '/work/thread',
      'worktree_kept' => 'It has uncommitted files.',
    ]);
    $run->save();
    $input = ['thread' => $thread->uuid()];
    $this->assertFailure($this->runTool('bakers_thread_delete', $input), 'did not close');

    $run->markClosed(1)->save();
    self::assertSame([
      'branch' => 'thread/0123456789ab',
      'worktree' => '/work/thread',
      'worktree_reason' => 'It has uncommitted files.',
    ], $this->outputs($this->runTool('bakers_thread_delete', $input)));
    $this->assertUnreadable('bakers_thread_read', $thread);
  }

  /**
   * A thread that may still have an agent is ended first.
   */
  #[TestWith(['waiting'])]
  #[TestWith(['running'])]
  public function testOpenThreadIsNotDeleted(string $state): void {
    $thread = $this->thread('Ask', $state);
    $this->assertFailure($this->runTool('bakers_thread_delete', ['thread' => $thread->uuid()]), "The thread is $state. End it first.");
    self::assertSame($state, $this->outputs($this->runTool('bakers_thread_read', ['thread' => $thread->uuid()]))['state']);
  }

  /**
   * A lead reads the thread but changes nothing, also as an administrator.
   */
  #[TestWith([FALSE])]
  #[TestWith([TRUE])]
  public function testLeadIsRefused(bool $administrator): void {
    $thread = $this->thread('Ask');
    $lead = $this->actAs('lead', TRUE);
    if ($administrator) {
      $this->makeAdministrator($lead);
    }
    $input = ['thread' => $thread->uuid()];
    $this->assertFailure($this->runTool('bakers_thread_update', $input + ['title' => 'Theirs']), 'owner may do this.');
    $this->assertFailure($this->runTool('bakers_thread_delete', $input), 'owner may do this.');
    self::assertSame('Ask', $this->outputs($this->runTool('bakers_thread_read', $input))['title']);
  }

  /**
   * An outsider learns nothing about the thread.
   */
  public function testUnreadable(): void {
    $thread = $this->thread('Hidden');
    $this->actAs('outsider', FALSE);
    $this->assertUnreadable('bakers_thread_update', $thread);
    $this->assertUnreadable('bakers_thread_delete', $thread);
  }

}
