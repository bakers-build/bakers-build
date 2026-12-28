<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Core\Database\Database;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\bb_track\BillingSheets;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Entity\Worklog;

/**
 * The service, account and worklog fixtures of the billing sheet tests.
 *
 * For WorkTimeTestBase tests.
 */
trait BillingSheetFixtureTrait {

  /**
   * The service under test.
   */
  private function sheets(): BillingSheets {
    return $this->container->get('bb_track.billing_sheets');
  }

  /**
   * The fixture account, freshly loaded.
   */
  private function account(): Account {
    $account = $this->container->get('entity_type.manager')->getStorage('bb_track_account')->loadUnchanged($this->accountId);
    assert($account instanceof Account);
    return $account;
  }

  /**
   * Saves a worklog of the peer on the fixture account, an hour by default.
   *
   * @param string $date
   *   The work date.
   * @param array<string, mixed> $values
   *   Overrides of `state`, `voided`, `project_id`, `account_id`, `owner`,
   *   `seconds`, `ticket_id` or `description`.
   */
  private function worklog(string $date, array $values = []): Worklog {
    $entry = Worklog::create([
      'owner_user_id' => $values['owner'] ?? $this->peer->id(),
      'work_date' => $date,
      'timezone' => 'UTC',
      'duration_seconds' => $values['seconds'] ?? 3600,
      'description' => $values['description'] ?? 'Work',
      'state' => $values['state'] ?? 'recorded',
      'project_id' => $values['project_id'] ?? $this->project->id(),
      'account_id' => $values['account_id'] ?? $this->accountId,
      'ticket_id' => $values['ticket_id'] ?? NULL,
    ]);
    assert($entry instanceof Worklog);
    LegacyWorklogFixture::save($entry);
    if (!empty($values['voided'])) {
      $this->voidWorklog($entry);
    }
    return $entry;
  }

  /**
   * Marks the stored worklog non-billable.
   */
  private function makeNonBillable(Worklog $entry): void {
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->loadUnchanged($entry->id());
    assert($stored instanceof Worklog);
    $stored->setNonBillable(TRUE)->save();
  }

  /**
   * Marks the worklog voided in storage, as a replacing edit does.
   */
  private function voidWorklog(Worklog $entry): void {
    $this->container->get('database')->update('bb_track_worklog')
      ->fields(['voided' => 1])->condition('id', $entry->id())->execute();
    $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->resetCache([$entry->id()]);
  }

  /**
   * The worklog ids on the sheet, ascending.
   *
   * @return list<int>
   *   The ids.
   */
  private function members(BillingSheet $sheet): array {
    $ids = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->getQuery()->accessCheck(FALSE)
      ->condition('billing_sheet_id', $sheet->id())->sort('id')->execute();
    return array_map('intval', array_values($ids));
  }

  /**
   * Holds a WorkTimeMutation lock the way a parallel request would.
   *
   * Needs the real 'lock' service, not the kernel test's null backend.
   *
   * @return callable
   *   Releases the lock.
   */
  private function holdLockAsAnotherRequest(string $key): callable {
    $database = $this->container->get('database');
    if ($database->driver() === 'mysql') {
      Database::addConnectionInfo('other_request', 'default', Database::getConnectionInfo()['default']);
      $other = Database::getConnection('default', 'other_request');
      self::assertSame(1, (int) $other->query('SELECT GET_LOCK(:key, 0)', [':key' => $key])->fetchField());
      return static fn() => $other->query('SELECT RELEASE_LOCK(:key)', [':key' => $key]);
    }
    $other = new DatabaseLockBackend($database);
    self::assertTrue($other->acquire($key));
    return static fn() => $other->release($key);
  }

}
