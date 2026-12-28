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

}
