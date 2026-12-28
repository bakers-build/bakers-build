<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Covers bakers_thread_start and bakers_thread_end.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ThreadMoveToolsTest extends ThreadToolTestBase {

  /**
   * The runner's owner starts and ends a thread.
   */
  public function testOwnerMovesThread(): void {
    $input = ['thread' => $this->thread('Ask')->uuid()];
    foreach (['start' => 'waiting', 'end' => 'ended'] as $move => $state) {
      self::assertSame($input['thread'], $this->outputs($this->runTool('bakers_thread_' . $move, $input))['uuid']);
      self::assertSame($state, $this->outputs($this->runTool('bakers_thread_read', $input))['state']);
    }
    $this->assertFailure($this->runTool('bakers_thread_start', $input), 'The thread is ended and cannot take the move');
  }

  /**
   * A lead reads the thread but moves it nowhere, also as an administrator.
   */
  #[TestWith([FALSE])]
  #[TestWith([TRUE])]
  public function testLeadIsRefused(bool $administrator): void {
    $threads = [
      'start' => $this->thread('A'),
      'end' => $this->thread('B', 'waiting'),
    ];
    $lead = $this->actAs('lead', TRUE);
    if ($administrator) {
      $this->makeAdministrator($lead);
    }
    foreach ($threads as $move => $thread) {
      $this->assertFailure($this->runTool('bakers_thread_' . $move, ['thread' => $thread->uuid()]), 'owner may do this.');
      self::assertSame($thread->getThreadState(), $this->outputs($this->runTool('bakers_thread_read', ['thread' => $thread->uuid()]))['state']);
    }
  }

  /**
   * An outsider learns nothing about the thread.
   */
  public function testUnreadable(): void {
    $thread = $this->thread('Hidden');
    $this->actAs('outsider', FALSE);
    foreach (['start', 'end'] as $move) {
      $this->assertUnreadable('bakers_thread_' . $move, $thread);
    }
  }

}
