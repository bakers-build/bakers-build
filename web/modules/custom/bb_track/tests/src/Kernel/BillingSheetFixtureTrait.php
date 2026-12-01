<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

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

}
