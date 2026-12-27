<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\bb_track\Entity\BillingSheet;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The update hook makes existing fixed fees Single and marks billed ones.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class FeeKindUpdateTest extends WorkTimeTestBase {

  use BillingSheetFixtureTrait;
  use FeeFixtureTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installFees();
  }

  /**
   * Only sheets billed as fixed fee get the key; a second run changes nothing.
   */
  public function testUpdateMarksFixedFeesOnly(): void {
    $this->account()->set('billing_type', 'fixed_fee')->set('fixed_fee', '1500')->save();
    $fixed = $this->storedSheet('fixed_fee', 'billed');
    $hourly = $this->storedSheet('time_material', 'billed');
    $draft = $this->storedSheet(NULL, 'draft');
    $snapshot = $fixed->get('snapshot')->value;
    $this->container->get('module_handler')->loadInclude('bb_track', 'install');
    foreach ([1, 2] as $run) {
      bb_track_update_11004();
      $account = $this->account();
      self::assertSame(['single', 1500.0], [$account->get('fee_kind')->value, (float) $account->get('fixed_fee')->value], "Run $run");
      self::assertTrue($account->get('fee_planned')->isEmpty() && $account->get('fee_released')->isEmpty());
      self::assertSame([['single'], [], []], array_map($this->fees(...), [$fixed, $hourly, $draft]), "Run $run");
    }
    self::assertSame($snapshot, BillingSheet::load($fixed->id())?->get('snapshot')->value);
  }

  /**
   * Accounts of other types get no fee kind.
   */
  public function testOtherTypesStayWithoutKind(): void {
    $this->container->get('module_handler')->loadInclude('bb_track', 'install');
    bb_track_update_11004();
    self::assertNull($this->account()->get('fee_kind')->value);
  }

  /**
   * A sheet as stored before fees existed.
   */
  private function storedSheet(?string $type, string $state): BillingSheet {
    $sheet = $this->sheetWithFees($state);
    $sheet->set('snapshot', $type === NULL ? NULL : json_encode(['billing_type' => $type], JSON_THROW_ON_ERROR))->save();
    return $sheet;
  }

  /**
   * The stored fee keys.
   *
   * @return list<string>
   *   The keys.
   */
  private function fees(BillingSheet $sheet): array {
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_track_billing_sheet')->loadUnchanged($sheet->id());
    assert($stored instanceof BillingSheet);
    return array_column($stored->get('fees')->getValue(), 'value');
  }

}
