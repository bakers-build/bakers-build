<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_change_log\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The change log through its tool.
 */
#[Group('bb_change_log')]
#[RunTestsInSeparateProcesses]
final class ChangeListToolTest extends ChangeLogTestBase {

  /**
   * The first call names the number, the next one tells what happened since.
   */
  public function testTellsWhatHappenedSinceTheLastNumber(): void {
    $this->ticket('T-1');
    $first = $this->outputs($this->runTool('bakers_change_list', []));
    self::assertSame(['changes', 'last', 'more', 'full_read'], array_keys($first));
    self::assertTrue($first['full_read']);

    $ticket = $this->ticket('T-2');
    $this->comment($ticket);
    $next = $this->outputs($this->runTool('bakers_change_list', ['last' => $first['last'], 'limit' => 1]));
    self::assertSame([['type' => 'bb_ticket', 'uuid' => $ticket->uuid(), 'operation' => 'added']], $next['changes']);
    self::assertTrue($next['more']);
    self::assertFalse($next['full_read']);
    self::assertGreaterThan($first['last'], $next['last']);
  }

  /**
   * The limit is 1 to 500.
   */
  public function testRefusesOtherLimits(): void {
    foreach ([0, 501] as $limit) {
      $this->assertFailure($this->runTool('bakers_change_list', ['limit' => $limit]), 'limit must be 1-500');
    }
    $this->outputs($this->runTool('bakers_change_list', ['limit' => 500]));
  }

  /**
   * Another workspace's contributor is told nothing.
   */
  public function testForeignContributorSeesNothing(): void {
    $this->ticket('T-3')->delete();
    $this->foreignWorkspace();
    self::assertSame([], $this->outputs($this->runTool('bakers_change_list', []))['changes']);
  }

}
