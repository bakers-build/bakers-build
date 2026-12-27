<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Entity\MilestoneFee;

/**
 * The fees of fixed-fee accounts: which are taken by a billing sheet.
 *
 * A fee has a key: single, milestone:<milestone uuid> or month:YYYY-MM.
 */
final class AccountFees {

  /**
   * Constructs the fee service.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entities,
  ) {}

  /**
   * The fee keys on a draft or billed sheet of the account.
   *
   * Writers call it inside the account lock.
   *
   * @return array<string, int>
   *   The sheet id per fee key.
   */
  public function takenKeys(Account $account): array {
    $storage = $this->entities->getStorage('bb_track_billing_sheet');
    $ids = $account->isNew() ? [] : $storage->getQuery()->accessCheck(FALSE)
      ->condition('account_id', $account->id())
      ->condition('state', 'voided', '<>')
      ->exists('fees')
      ->sort('id')->execute();
    $storage->resetCache($ids);
    $taken = [];
    foreach ($storage->loadMultiple($ids) as $sheet) {
      assert($sheet instanceof BillingSheet);
      foreach (array_column($sheet->get('fees')->getValue(), 'value') as $key) {
        $taken[$key] = (int) $sheet->id();
      }
    }
    return $taken;
  }

  /**
   * The account's milestone fees in their order, keyed by fee key.
   *
   * @return array<string, \Drupal\bb_track\Entity\MilestoneFee>
   *   The fees.
   */
  public function milestoneFees(Account $account): array {
    if ($account->isNew()) {
      return [];
    }
    $storage = $this->entities->getStorage('bb_track_milestone_fee');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('account_id', $account->id())->sort('weight')->sort('id')->execute();
    $fees = [];
    foreach ($storage->loadMultiple($ids) as $fee) {
      assert($fee instanceof MilestoneFee);
      $fees['milestone:' . $fee->get('milestone_id')->entity?->uuid()] = $fee;
    }
    return $fees;
  }

}
