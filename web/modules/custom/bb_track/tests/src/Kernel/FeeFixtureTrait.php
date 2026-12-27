<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\bb_core\Entity\BbMilestone;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Entity\MilestoneFee;

/**
 * Milestones, their fees and sheets holding fee keys, for WorkTimeTestBase.
 */
trait FeeFixtureTrait {

  /**
   * Installs what fee tests need beyond the base.
   */
  private function installFees(): void {
    $this->installEntitySchema('bb_milestone');
  }

  /**
   * A milestone of the fixture project, unless another project is given.
   */
  private function milestone(string $name, ?string $date = NULL, ?int $project = NULL): BbMilestone {
    $milestone = BbMilestone::create([
      'name' => $name,
      'date' => $date,
      'project_id' => $project ?? $this->project->id(),
    ]);
    assert($milestone instanceof BbMilestone);
    $milestone->save();
    return $milestone;
  }

  /**
   * Turns the fixture account into one with this milestone fee, unreleased.
   */
  private function milestoneFee(BbMilestone $milestone, string $fee = '1000'): MilestoneFee {
    $this->account()->set('billing_type', 'fixed_fee')->set('fee_kind', 'milestones')->set('fixed_fee', NULL)->save();
    $entity = MilestoneFee::create([
      'account_id' => $this->accountId,
      'milestone_id' => $milestone->id(),
      'fee' => $fee,
      'weight' => 0,
    ]);
    assert($entity instanceof MilestoneFee);
    $entity->checkedWrite = TRUE;
    $entity->save();
    return $entity;
  }

  /**
   * A sheet of the fixture account holding these fee keys, as stored.
   */
  private function sheetWithFees(string $state, string ...$keys): BillingSheet {
    $sheet = BillingSheet::create([
      'workspace_id' => $this->fixtureWorkspace()->id(),
      'account_id' => $this->accountId,
      'number' => 'BS-2026-' . uniqid(),
      'sequence' => 1,
      'period_from' => '2026-08-01',
      'period_to' => '2026-08-31',
      'state' => $state,
      'fees' => $keys,
      'owner_user_id' => $this->employee->id(),
    ]);
    assert($sheet instanceof BillingSheet);
    $sheet->save();
    return $sheet;
  }

}
