<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers bakers_thread_list.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ThreadListToolTest extends ThreadToolTestBase {

  /**
   * A project member pages through the threads, newest first.
   */
  public function testMemberListsThreads(): void {
    $first = $this->thread('First');
    $second = $this->thread('Second', 'waiting');
    $this->actAs('colleague', TRUE);
    $project = (string) $this->project->uuid();

    $page = $this->outputs($this->runTool('bakers_thread_list', ['project' => $project, 'limit' => 1]));
    self::assertSame([$second->uuid()], array_column($page['threads'], 'uuid'));
    self::assertSame(['waiting', 'My runner'], [$page['threads'][0]['state'], $page['threads'][0]['conductor_label']]);
    $input = ['project' => $project, 'offset' => $page['next_offset']];
    $next = $this->outputs($this->runTool('bakers_thread_list', $input));
    self::assertSame([$first->uuid()], array_column($next['threads'], 'uuid'));
    self::assertNull($next['next_offset']);
  }

  /**
   * Without access to the project nothing is listed.
   */
  public function testOutsiderIsRefused(): void {
    $this->thread('Hidden');
    $this->actAs('outsider', FALSE);
    $this->assertFailure($this->runTool('bakers_thread_list', ['project' => (string) $this->project->uuid()]), 'does not exist or is not readable');
  }

  /**
   * With a ticket only its threads are listed, newest first and paged.
   */
  public function testTicketNarrowsTheList(): void {
    $ticket = $this->ticket('TH-1');
    $first = $this->thread('First', 'new', $ticket);
    $this->thread('Other ticket', 'new', $this->ticket('TH-2'));
    $second = $this->thread('Second', 'new', $ticket);
    $this->thread('Project');
    $this->actAs('colleague', TRUE);
    $input = ['project' => (string) $this->project->uuid(), 'limit' => 1];

    $page = $this->outputs($this->runTool('bakers_thread_list', $input + ['ticket' => $ticket->getIdentifier()]));
    self::assertSame([$second->uuid()], array_column($page['threads'], 'uuid'));
    self::assertSame($ticket->getIdentifier(), $page['threads'][0]['ticket']);
    $next = $this->outputs($this->runTool('bakers_thread_list', $input + [
      'ticket' => $ticket->uuid(),
      'offset' => $page['next_offset'],
    ]));
    self::assertSame([$first->uuid()], array_column($next['threads'], 'uuid'));
    self::assertNull($next['next_offset']);
  }

  /**
   * A ticket the caller cannot read is reported, not ignored.
   */
  public function testUnreadableTicketIsRefused(): void {
    $ticket = $this->ticket('TH-1');
    $this->thread('Hidden', 'new', $ticket);
    $input = ['project' => (string) $this->project->uuid()];
    $this->assertFailure($this->runTool('bakers_thread_list', $input + ['ticket' => 'TH-404']), 'Ticket TH-404 does not exist or is not readable.');
    $this->actAs('outsider', FALSE);
    $this->assertFailure($this->runTool('bakers_thread_list', $input + ['ticket' => $ticket->uuid()]), 'does not exist or is not readable');
  }

}
