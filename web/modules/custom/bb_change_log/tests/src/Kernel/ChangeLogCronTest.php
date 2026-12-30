<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_change_log\Kernel;

use Drupal\bb_change_log\Hook\ChangeLogHooks;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Cron removes entries after 30 days and says so to clients that need them.
 */
#[Group('bb_change_log')]
#[RunTestsInSeparateProcesses]
final class ChangeLogCronTest extends ChangeLogTestBase {

  /**
   * Makes every stored entry this many days old.
   */
  private function age(int $days): void {
    $this->container->get('database')->update('bb_change_log')->fields(['changed' => time() - $days * 86400])->execute();
  }

  /**
   * Entries nobody asked for yet are numbered before old ones go.
   */
  public function testRemovesOldEntriesByNumber(): void {
    $old = $this->log()->since(NULL, $this->actor, 1)['last'];
    $this->ticket('C-1');
    $this->age(31);
    $seen = $this->log()->since(NULL, $this->actor, 1)['last'];
    $young = $this->ticket('C-2');
    $this->container->get(ChangeLogHooks::class)->cron();
    self::assertSame([], preg_grep('/^bb_ticket:' . ((int) $young->id() - 1) . ' /', $this->rows()));
    self::assertTrue($this->log()->since($old, $this->actor, 500)['full_read']);
    $answer = $this->log()->since($seen, $this->actor, 500);
    self::assertFalse($answer['full_read'], 'Nothing after this number is gone.');
    self::assertSame([$young->uuid() => 'bb_ticket added'], self::byUuid($answer));
  }

  /**
   * The newest entry stays, so numbers never start again.
   */
  public function testKeepsTheNewestEntry(): void {
    $this->ticket('C-3');
    $last = $this->log()->since(NULL, $this->actor, 1)['last'];
    $this->age(31);
    $this->container->get(ChangeLogHooks::class)->cron();
    self::assertCount(1, $this->rows());
    self::assertFalse($this->log()->since($last, $this->actor, 1)['full_read']);
    $this->ticket('C-4');
    self::assertGreaterThan($last, $this->log()->since($last, $this->actor, 500)['last']);
  }

}
