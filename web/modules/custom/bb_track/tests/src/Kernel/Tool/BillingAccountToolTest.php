<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel\Tool;

use Drupal\Tests\bb_track\Kernel\BillingSheetFixtureTrait;
use Drupal\Tests\bb_track\Kernel\FeeFixtureTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The billing account tools: read with figures, change fees, release.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class BillingAccountToolTest extends TimeToolTestBase {

  use BillingSheetFixtureTrait;
  use FeeFixtureTrait;

  private const READ = 'bakers_billing_account_read';
  private const UPDATE = 'bakers_billing_account_update';
  private const RELEASE = 'bakers_billing_account_release';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installFees();
  }

  /**
   * An editor sets milestone fees, releases one, takes it back and reads all.
   */
  public function testEditorManagesFees(): void {
    $account = $this->account()->uuid();
    $design = $this->milestone('Design', '2027-01-31');
    $launch = $this->milestone('Launch');
    $this->worklog('2026-08-04');
    $written = $this->outputs($this->runTool(self::UPDATE, [
      'account' => $account,
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'milestones',
      'hourly_rate' => '80',
      'milestone_fees' => [
        ['milestone' => $design->uuid(), 'fee' => '500'],
        ['milestone' => 'Launch', 'fee' => '700.50'],
      ],
    ]))['account'];
    self::assertSame('milestones', $written['fee_kind']);
    self::assertSame(['Design', 'Launch'], array_column($written['fees'], 'label'));

    $key = 'milestone:' . $design->uuid();
    $released = $this->outputs($this->runTool(self::RELEASE, ['account' => $account, 'fee' => $key]))['account'];
    self::assertSame(50000, $released['total']['ready_amount']);
    self::assertSame((int) $this->employee->id(), $released['fees'][0]['released_by']['uid']);
    $this->assertFailure($this->runTool(self::RELEASE, ['account' => $account, 'fee' => $key]), 'already released');

    $read = $this->outputs($this->runTool(self::READ, ['account' => $account]))['accounts'];
    self::assertSame([$released], $read);
    self::assertSame($account, $read[0]['uuid']);
    self::assertSame(['uuid' => $this->project->uuid(), 'name' => 'Work'], $read[0]['project']);
    self::assertSame([
      'budget' => 120050,
      'recorded_seconds' => 3600,
      'recorded_amount' => 8000,
      'remaining' => 112050,
      'ready_seconds' => 0,
      'ready_amount' => 50000,
    ], $read[0]['total']);

    $back = ['account' => $account, 'fee' => $key, 'take_back' => TRUE];
    $taken_back = $this->outputs($this->runTool(self::RELEASE, $back))['account'];
    self::assertSame(0, $taken_back['total']['ready_amount']);

    // A list replaces the stored one; without a list the fees stay.
    $this->outputs($this->runTool(self::UPDATE, ['account' => $account, 'hourly_rate' => '']));
    $list = [['milestone' => $launch->uuid(), 'fee' => '900']];
    $changed = $this->outputs($this->runTool(self::UPDATE, ['account' => $account, 'milestone_fees' => $list]))['account'];
    self::assertSame([90000], array_column($changed['fees'], 'budget'));
    self::assertNull($changed['rate']);
    self::assertNull($changed['total']['recorded_amount']);

    $delete = ['project' => $this->project->uuid(), 'milestone' => $launch->uuid()];
    $this->assertFailure($this->runTool('bakers_milestone_delete', $delete), 'remove the fee first');
  }

  /**
   * A project's accounts are read together; a sheet takes and drops fees.
   */
  public function testProjectReadAndSheetFees(): void {
    $account = $this->account()->uuid();
    $this->container->get('bb_track.assignments')->saveAccount((int) $this->project->id(), ['name' => 'Other work']);
    $read = $this->outputs($this->runTool(self::READ, ['project' => $this->project->uuid()]))['accounts'];
    self::assertSame(['Other work', 'Project work'], array_column($read, 'name'));

    $terms = [
      'account' => $account,
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'monthly',
      'fixed_fee' => '100',
      'month_first' => '2026-01',
    ];
    $this->outputs($this->runTool(self::UPDATE, $terms));
    $this->assertFailure($this->runTool(self::RELEASE, ['account' => $account, 'fee' => 'month:2026-01']), 'is not released');
    $sheet = $this->outputs($this->runTool('bakers_billing_sheet_create', [
      'account' => $account,
      'from' => '2026-01-01',
      'to' => '2026-01-31',
      'fees' => ['month:2026-01'],
    ]))['sheet'];
    self::assertSame([['key' => 'month:2026-01', 'label' => '2026-01', 'amount' => 10000]], $sheet['fees']);
    self::assertSame(10000, $sheet['totals']['amount']);
    $swap = ['sheet' => $sheet['uuid'], 'add_fees' => ['month:2026-02'], 'remove_fees' => ['month:2026-01']];
    $swapped = $this->outputs($this->runTool('bakers_billing_sheet_update', $swap))['sheet'];
    self::assertSame(['month:2026-02'], array_column($swapped['fees'], 'key'));
    $read = $this->outputs($this->runTool(self::READ, ['account' => $account]))['accounts'][0];
    self::assertSame([NULL, $sheet['uuid']], [$read['fees'][0]['sheet'], $read['fees'][1]['sheet']['uuid']]);
  }

  /**
   * Bad input is refused with its reason.
   */
  public function testRefusals(): void {
    $account = ['account' => $this->account()->uuid()];
    $this->assertFailure($this->runTool(self::READ, []), 'Give an account or a project');
    $this->assertFailure($this->runTool(self::READ, $account + ['project' => 'x']), 'Give an account or a project');
    $this->assertFailure($this->runTool(self::UPDATE, $account), 'Nothing to change');
    $this->assertFailure($this->runTool(self::UPDATE, $account + ['fixed_fee' => '5']), 'ixed fee');
    $fixed = $account + ['billing_type' => 'fixed_fee', 'fee_kind' => 'milestones'];
    $unknown = $fixed + ['milestone_fees' => [['milestone' => 'Nowhere', 'fee' => '5']]];
    $this->assertFailure($this->runTool(self::UPDATE, $unknown), 'Milestone Nowhere is not one of');
    $this->assertFailure($this->runTool(self::RELEASE, $account + ['fee' => 'single']), 'no fee single');
    self::assertSame('time_material', $this->account()->get('billing_type')->value);
  }

  /**
   * An hours budget of a non-billable account may start anew each month.
   */
  public function testNonBillableBudgetResetsMonthly(): void {
    $written = $this->outputs($this->runTool(self::UPDATE, [
      'account' => $this->account()->uuid(),
      'billing_type' => 'non_billable',
      'budget_kind' => 'hours',
      'budget_value' => '20',
      'budget_resets_monthly' => TRUE,
    ]))['account'];
    self::assertSame(['non_billable', TRUE], [$written['billing_type'], $written['budget_resets_monthly']]);
  }

  /**
   * Only editors and billing managers see prices; others find no account.
   */
  public function testOthersFindNothing(): void {
    $account = ['account' => $this->account()->uuid()];
    $this->as($this->peer);
    $calls = [
      [self::READ, $account],
      [self::READ, ['project' => $this->project->uuid()]],
      [self::READ, ['project' => 'NOPE']],
      [self::READ, ['account' => '00000000-0000-4000-8000-000000000000']],
      [self::UPDATE, $account + ['hourly_rate' => '1']],
      [self::RELEASE, $account + ['fee' => 'single']],
    ];
    foreach ($calls as [$tool, $input]) {
      $this->assertFailure($this->runTool($tool, $input), 'Billing account not found.');
    }

    // Whoever edits the project but manages no billing reads and changes.
    $this->peer->addRole($this->createRole(['update own bb_project']))->save();
    $this->project->set('owner_user_id', $this->peer->id())->save();
    // A new request: no cached access, no account holding the old project.
    $this->container->get('entity_type.manager')->getAccessControlHandler('bb_project')->resetCache();
    $this->container->get('entity_type.manager')->getStorage('bb_track_account')->resetCache();
    self::assertFalse($this->sheets()->mayManage($this->peer, $this->fixtureWorkspace()));
    $this->outputs($this->runTool(self::READ, $account));
    $this->outputs($this->runTool(self::UPDATE, $account + ['hourly_rate' => '90']));
  }

}
