<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_change_log\Kernel;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\bb_change_log\ChangeLog;
use Drupal\bb_core\Access\BbWorkspaceReadScopeInterface;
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
    $this->container->get('module_handler')->invoke('bb_change_log', 'cron');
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
    $this->container->get('module_handler')->invoke('bb_change_log', 'cron');
    self::assertCount(1, $this->rows());
    self::assertFalse($this->log()->since($last, $this->actor, 1)['full_read']);
    $this->ticket('C-4');
    self::assertGreaterThan($last, $this->log()->since($last, $this->actor, 500)['last']);
  }

  /**
   * A reader that cron overtakes is told to read everything.
   */
  public function testAsksForFullReadWhenCronOvertakesTheReader(): void {
    $old = $this->log()->since(NULL, $this->actor, 1)['last'];
    $this->ticket('C-5');
    $this->age(31);
    $this->ticket('C-6');
    // Asked after the number was checked and before the rows are read.
    $scope = $this->createStub(BbWorkspaceReadScopeInterface::class);
    $scope->method('isBypassed')->willReturnCallback(function (): bool {
      $this->log()->purge();
      return TRUE;
    });
    $answer = $this->logWith($this->container->get('lock'), $scope)->since($old, $this->actor, 500);
    self::assertTrue($answer['full_read']);
  }

  /**
   * Who lost the lock stops, so that no late number is given out.
   */
  public function testStopsNumberingWithoutTheLock(): void {
    $this->forget();
    $insert = $this->container->get('database')->insert('bb_change_log')
      ->fields(['entity_type', 'entity_id', 'operation', 'changed']);
    foreach (range(1, 1500) as $id) {
      $insert->values(['bb_ticket', $id, 'changed', 1]);
    }
    $insert->execute();
    $lock = $this->createStub(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE, FALSE);
    $this->logWith($lock, $this->container->get('bb_core.workspace_read_scope'))->newest();
    self::assertSame(1000, $this->numbered());
    $this->log()->newest();
    self::assertSame(1500, $this->numbered());
  }

  /**
   * How many different numbers are given out.
   */
  private function numbered(): int {
    return (int) $this->container->get('database')
      ->query('SELECT COUNT(DISTINCT position) FROM {bb_change_log}')->fetchField();
  }

  /**
   * The log with another lock or read scope.
   */
  private function logWith(LockBackendInterface $lock, BbWorkspaceReadScopeInterface $scope): ChangeLog {
    return new ChangeLog(
      $this->container->get('database'),
      $this->container->get('datetime.time'),
      $lock,
      $this->container->get('keyvalue'),
      $this->container->get('entity_type.manager'),
      $scope,
    );
  }

}
