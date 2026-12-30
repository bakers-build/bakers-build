<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_change_log\Kernel;

use Drupal\Core\Database\Database;
use Drupal\bb_change_log\ChangeLog;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Two overlapping writes on two connections, with a question in between.
 *
 * Needs MariaDB: run it with SIMPLETEST_DB=mysql://db:db@db/db.
 */
#[Group('bb_change_log')]
#[RunTestsInSeparateProcesses]
final class ChangeLogConcurrencyTest extends ChangeLogTestBase {

  /**
   * The write that began first and commits last is not missed.
   */
  public function testALateCommitIsTold(): void {
    $database = $this->container->get('database');
    if ($database->databaseType() !== 'mysql') {
      self::markTestSkipped('An in-memory SQLite database has one connection.');
    }
    $slow = $this->ticket('CC-1');
    $start = $this->log()->since(NULL, $this->actor, 1)['last'];

    Database::addConnectionInfo('default', 'second', Database::getConnectionInfo()['default']);
    $second = Database::getConnection('second');
    $transaction = $second->startTransaction();
    (new ChangeLog(
      $second,
      $this->container->get('datetime.time'),
      $this->container->get('lock'),
      $this->container->get('keyvalue'),
      $this->container->get('entity_type.manager'),
      $this->container->get('bb_core.workspace_read_scope'),
    ))->changed('bb_ticket', [(int) $slow->id()]);

    // The reader must not wait for the open write either.
    $database->query('SET SESSION innodb_lock_wait_timeout = 1');
    $fast = $this->ticket('CC-2');
    $between = $this->log()->since($start, $this->actor, 500);
    self::assertSame([$fast->uuid() => 'bb_ticket added'], self::byUuid($between));

    $transaction->commitOrRelease();
    unset($transaction);
    $after = $this->log()->since($between['last'], $this->actor, 500);
    self::assertSame([$slow->uuid() => 'bb_ticket changed'], self::byUuid($after));
    self::assertFalse($after['full_read']);
    Database::closeConnection('second');
  }

}
