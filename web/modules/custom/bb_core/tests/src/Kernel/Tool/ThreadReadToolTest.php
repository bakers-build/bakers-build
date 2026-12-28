<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers bakers_thread_read.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ThreadReadToolTest extends ThreadToolTestBase {

  /**
   * A project member reads title, state, ticket and runner.
   */
  public function testMemberReadsThread(): void {
    $ticket = $this->ticket('TH-1');
    $thread = $this->thread('Ask');
    $thread->set('ticket_id', $ticket->id())->save();
    $this->actAs('colleague', TRUE);

    $out = $this->outputs($this->runTool('bakers_thread_read', ['thread' => $thread->uuid()]));

    unset($out['created']);
    self::assertSame([
      'uuid' => $thread->uuid(),
      'title' => 'Ask',
      'state' => 'new',
      'project' => $this->project->uuid(),
      'ticket' => $ticket->getIdentifier(),
      'conductor' => $this->runner->uuid(),
      'conductor_label' => 'My runner',
      'owner' => 'actor',
    ], $out);
  }

  /**
   * A thread whose runner was deleted is still read.
   */
  public function testReadsThreadWithoutRunner(): void {
    $thread = $this->thread('Ask');
    $this->runner->delete();
    $out = $this->outputs($this->runTool('bakers_thread_read', ['thread' => $thread->uuid()]));
    self::assertSame(['ended', NULL, NULL], [$out['state'], $out['conductor'], $out['conductor_label']]);
  }

  /**
   * An outsider learns nothing about the thread.
   */
  public function testUnreadable(): void {
    $thread = $this->thread('Hidden');
    $this->actAs('outsider', FALSE);
    $this->assertUnreadable('bakers_thread_read', $thread);
  }

}
