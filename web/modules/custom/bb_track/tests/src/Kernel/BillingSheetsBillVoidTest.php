<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Entity\Worklog;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Billing a sheet with its snapshot, and voiding it.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class BillingSheetsBillVoidTest extends WorkTimeTestBase {

  use BillingSheetFixtureTrait;
  use FeeFixtureTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installFees();
    $this->account()->set('hourly_rate', '80.00')->save();
  }

  /**
   * Bill needs a reference and a member, and only a draft is billed.
   */
  public function testBillRefusals(): void {
    $entry = $this->worklog('2026-08-04');
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    $this->assertRefused('reference', fn() => $this->sheets()->bill($sheet, '  '));
    $this->assertRefused('255 characters', fn() => $this->sheets()->bill($sheet, str_repeat('x', 256)));
    $this->sheets()->update($sheet, [], [$entry->uuid()], NULL);
    $this->assertRefused('no worklog', fn() => $this->sheets()->bill($sheet, 'INV-1'));
    $this->sheets()->update($sheet, [$entry->uuid()], [], NULL);
    $this->sheets()->bill($sheet, 'INV-1');
    $this->assertRefused('Only a draft', fn() => $this->sheets()->bill($sheet, 'INV-2'));
  }

  /**
   * Bill sets state, reference, billed and billed_by, and freezes the read.
   */
  public function testBilledReadIgnoresLaterChanges(): void {
    $this->worklog('2026-08-04', ['seconds' => 5400]);
    $sheet = $this->sheets()->bill($this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL), ' INV-1 ');
    $stored = $this->reload($sheet);
    self::assertSame('billed', $stored->get('state')->value);
    self::assertSame('INV-1', $stored->get('external_reference')->value);
    self::assertSame($this->container->get('datetime.time')->getRequestTime(), (int) $stored->get('billed')->value);
    self::assertSame((int) $this->employee->id(), (int) $stored->get('billed_by')->target_id);
    self::assertNotEmpty($stored->get('snapshot')->value);

    $read = $this->sheets()->read($stored);
    self::assertSame('billed', $read['state']);
    self::assertSame('INV-1', $read['external_reference']);
    self::assertSame(['uid' => (int) $this->employee->id(), 'name' => 'employee'], $read['billed_by']);
    self::assertSame(12000, $read['totals']['amount']);
    $this->account()->set('hourly_rate', '120.00')->set('name', 'Renamed')->save();
    $this->peer->setUsername('someone-else')->save();
    // A fresh request would load the worklogs, and their owner, anew.
    $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->resetCache();
    self::assertSame($read, $this->sheets()->read($this->reload($sheet)));
  }

  /**
   * An edit committed while bill waited for the owner lock is in the snapshot.
   */
  public function testBillSnapshotsTheStoredWorklog(): void {
    $entry = $this->worklog('2026-08-04', ['seconds' => 5400]);
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    // A cached copy, then a concurrent edit straight to the database.
    $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->load($entry->id());
    $this->container->get('database')->update('bb_track_worklog')
      ->fields(['duration_seconds' => 7200])
      ->condition('id', $entry->id())
      ->execute();
    $read = $this->sheets()->read($this->sheets()->bill($sheet, 'INV-1'));
    self::assertSame(7200, $read['totals']['seconds']);
  }

  /**
   * Void frees the worklogs of a draft or billed sheet for a new sheet.
   */
  public function testVoidFreesTheWorklogs(): void {
    $this->worklog('2026-08-04');
    $draft = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    $draft = $this->sheets()->void($draft);
    self::assertSame('voided', $this->reload($draft)->get('state')->value);
    self::assertSame([], $this->members($draft));
    $this->assertRefused('voided', fn() => $this->sheets()->void($draft));

    $billed = $this->sheets()->bill($this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL), 'INV-1');
    $before = $this->sheets()->read($billed);
    $this->sheets()->void($billed);
    self::assertSame([], $this->members($billed));
    $read = $this->sheets()->read($this->reload($billed));
    self::assertSame('voided', $read['state']);
    $read['state'] = 'billed';
    self::assertSame($before, $read, 'A voided billed sheet keeps its snapshot.');

    $again = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    self::assertCount(1, $this->members($again));
  }

  /**
   * A voided draft reads the hours, amount and fees it had.
   */
  public function testVoidedDraftKeepsItsHoursAmountAndFees(): void {
    $entry = $this->worklog('2026-08-04', ['seconds' => 5400]);
    $draft = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    $before = $this->sheets()->read($draft);
    $this->sheets()->void($draft);
    self::assertEquals(['state' => 'voided'] + $before, $this->sheets()->read($this->reload($draft)));
    $open = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->loadUnchanged($entry->id());
    assert($open instanceof Worklog);
    self::assertSame('open', $open->get('billing_status')->value);

    // Later changes of the rate leave the voided sheet alone.
    $this->account()->set('hourly_rate', '120.00')->save();
    self::assertSame(12000, $this->sheets()->read($this->reload($draft))['totals']['amount']);

    $fees = $this->container->get('bb_track.account_fees');
    $fees->saveFees($this->account(), ['billing_type' => 'fixed_fee', 'fixed_fee' => '900'], NULL);
    $fees->release($this->account(), 'single');
    $draft = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL, ['single']);
    $this->sheets()->void($draft);
    self::assertNull($fees->fees($this->account())['single']['sheet'], 'The fee is free again.');
    $fees->takeBack($this->account(), 'single');
    $fees->saveFees($this->account(), ['fixed_fee' => '1000'], NULL);
    $read = $this->sheets()->read($this->reload($draft));
    self::assertSame([5400, 90000], [$read['totals']['seconds'], $read['totals']['amount']]);
    self::assertSame([['key' => 'single', 'label' => 'Fixed fee', 'amount' => 90000]], $read['fees']);
  }

  /**
   * A fixed-fee sheet is billed with a fee; voiding it frees that fee.
   */
  public function testFeesAreBilledOnceUntilVoided(): void {
    $fees = $this->container->get('bb_track.account_fees');
    $this->worklog('2026-08-04');
    $fees->saveFees($this->account(), ['billing_type' => 'fixed_fee', 'fixed_fee' => '900'], NULL);
    $hours_only = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    $this->assertRefused('at least one fee', fn() => $this->sheets()->bill($hours_only, 'INV-1'));

    $fees->release($this->account(), 'single');
    $sheet = $this->sheets()->update($hours_only, [], [], NULL, ['single']);
    self::assertSame(90000, $this->sheets()->read($sheet)['totals']['amount']);
    $this->sheets()->bill($sheet, 'INV-1');
    $this->assertRefused('already on billing sheet', fn() => $this->sheets()->create($this->account(), '2026-09-01', '2026-09-30', NULL, NULL, [
      'single',
    ]));
    try {
      $this->account()->set('fixed_fee', '1')->save();
      self::fail('A billed fee changed.');
    }
    catch (\DomainException $error) {
      self::assertStringContainsString('billing sheet', $error->getMessage());
    }

    $this->sheets()->void($sheet);
    self::assertSame(90000, $this->sheets()->read($sheet)['totals']['amount'], 'The voided sheet reads as billed.');
    $again = $this->sheets()->create($this->account(), '2026-09-01', '2026-09-30', NULL, NULL, ['single']);
    self::assertSame('INV-2', $this->sheets()->bill($again, 'INV-2')->get('external_reference')->value);
  }

  /**
   * Non-billable time is never billed, also from a draft made before.
   */
  public function testNonBillableAccountIsNeverBilled(): void {
    $this->worklog('2026-08-04');
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    $non_billable = fn(): int => $this->account()->set('billing_type', 'non_billable')->set('hourly_rate', NULL)->save();
    try {
      $non_billable();
      self::fail('An account with a draft became non-billable.');
    }
    catch (\DomainException $error) {
      self::assertStringContainsString('draft billing sheet', $error->getMessage());
    }

    // A draft left from before the change was refused.
    $this->storeType('non_billable');
    $this->assertRefused('non-billable', fn() => $this->sheets()->bill($sheet, 'INV-1'));
    self::assertSame('draft', $this->reload($sheet)->get('state')->value);
    $this->account()->set('name', 'Renamed')->save();

    $this->storeType('time_material');
    $this->sheets()->void($sheet);
    $non_billable();
    self::assertSame('non_billable', $this->account()->get('billing_type')->value);
  }

  /**
   * Stores a billing type without a rate, past the account's checks.
   */
  private function storeType(string $type): void {
    $this->container->get('database')->update('bb_track_account')
      ->fields(['billing_type' => $type, 'hourly_rate' => NULL])
      ->condition('id', $this->accountId)
      ->execute();
    $this->account();
  }

  /**
   * The stored sheet.
   */
  private function reload(BillingSheet $sheet): BillingSheet {
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_track_billing_sheet')->loadUnchanged($sheet->id());
    assert($stored instanceof BillingSheet);
    return $stored;
  }

  /**
   * Asserts the call is refused with the message.
   */
  private function assertRefused(string $message, callable $call): void {
    try {
      $call();
      self::fail("Not refused: $message");
    }
    catch (\InvalidArgumentException $error) {
      self::assertStringContainsString($message, $error->getMessage());
    }
  }

}
