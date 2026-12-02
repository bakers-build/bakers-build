<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\bb_track\Entity\Worklog;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A worklog's billing status mirrors its billing sheet.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class BillingStatusTest extends WorkTimeTestBase {

  use BillingSheetFixtureTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_track_billing_sheet');
  }

  /**
   * A new worklog is open.
   */
  public function testNewWorklogIsOpen(): void {
    self::assertSame('open', $this->billingStatus($this->worklog('2026-08-04')));
  }

  /**
   * Creating a sheet marks its members draft and leaves the rest open.
   */
  public function testCreateMarksMembersDraft(): void {
    $member = $this->worklog('2026-08-04');
    $outside = $this->worklog('2026-09-04');
    $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    self::assertSame(['draft', 'open'], [$this->billingStatus($member), $this->billingStatus($outside)]);
  }

  /**
   * Adding marks a worklog draft; removing reopens it.
   */
  public function testUpdateAddDraftRemoveOpen(): void {
    $first = $this->worklog('2026-08-04');
    $second = $this->worklog('2026-08-05');
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', [$first->uuid()], NULL);
    self::assertSame('open', $this->billingStatus($second));
    $this->sheets()->update($sheet, [$second->uuid()], [$first->uuid()], NULL);
    self::assertSame(['open', 'draft'], [$this->billingStatus($first), $this->billingStatus($second)]);
  }

  /**
   * Billing marks the members billed.
   */
  public function testBillMarksMembersBilled(): void {
    $entry = $this->worklog('2026-08-04');
    $this->sheets()->bill($this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL), 'INV-1');
    self::assertSame('billed', $this->billingStatus($entry));
  }

  /**
   * Voiding a draft or a billed sheet reopens its members.
   */
  public function testVoidDraftAndBilledReopen(): void {
    $entry = $this->worklog('2026-08-04');
    $this->sheets()->void($this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL));
    self::assertSame('open', $this->billingStatus($entry));
    $billed = $this->sheets()->bill($this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL), 'INV-1');
    self::assertSame('billed', $this->billingStatus($entry));
    $this->sheets()->void($billed);
    self::assertSame('open', $this->billingStatus($entry));
  }

  /**
   * A draft member moved to another account is open again.
   */
  public function testAccountMoveDropsDraftMemberToOpen(): void {
    $entry = $this->worklog('2026-08-04');
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    $other = $this->container->get('bb_track.assignments')->saveAccount((int) $this->project->id(), ['name' => 'Support']);
    $this->load($entry)->set('account_id', $other->id())->save();
    self::assertSame([], $this->members($sheet));
    self::assertSame('open', $this->billingStatus($entry));
  }

  /**
   * A voided member keeps mirroring its sheet: draft, then billed.
   */
  public function testVoidedMemberMirrorsItsSheet(): void {
    $this->worklog('2026-08-04');
    $voided = $this->worklog('2026-08-05');
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    $this->voidWorklog($voided);
    self::assertSame('draft', $this->billingStatus($voided));
    $this->sheets()->bill($sheet, 'INV-1');
    self::assertSame('billed', $this->billingStatus($voided));
  }

  /**
   * A deleted draft member leaves the sheet and no row.
   */
  public function testDeletedDraftMemberLeavesSheet(): void {
    $kept = $this->worklog('2026-08-04');
    $gone = $this->worklog('2026-08-05');
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    $this->load($gone)->delete();
    self::assertSame([(int) $kept->id()], $this->members($sheet));
    self::assertNull($this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->loadUnchanged($gone->id()));
    self::assertSame('draft', $this->billingStatus($kept));
  }

  /**
   * Neither a new row nor an ordinary save sets the status.
   */
  public function testOrdinarySaveCannotSetStatus(): void {
    $forged = Worklog::create([
      'owner_user_id' => $this->peer->id(),
      'work_date' => '2026-08-04',
      'timezone' => 'UTC',
      'duration_seconds' => 3600,
      'description' => 'Work',
      'project_id' => $this->project->id(),
      'account_id' => $this->accountId,
      'billing_status' => 'billed',
    ]);
    $this->assertGuarded(fn() => $forged->save());
    $entry = $this->worklog('2026-08-04');
    $this->assertGuarded(fn() => $this->load($entry)->set('billing_status', 'billed')->save());
    self::assertSame('open', $this->billingStatus($entry));
  }

  /**
   * An owner's ordinary edit of a draft member keeps it draft.
   */
  public function testOwnerEditOfDraftMemberKeepsDraft(): void {
    $entry = $this->worklog('2026-08-04');
    $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    $this->load($entry)->set('description', 'Refined')->save();
    self::assertSame('draft', $this->billingStatus($entry));
  }

  /**
   * Neither the owner nor a lead may edit the billing fields.
   */
  public function testStatusIsNotEditable(): void {
    $entry = $this->worklog('2026-08-04');
    foreach ([$this->peer, $this->employee] as $user) {
      foreach (['billing_status', 'billing_sheet_id'] as $field) {
        self::assertFalse($this->load($entry)->get($field)->access('edit', $user), $user->getAccountName() . ' ' . $field);
      }
    }
  }

  /**
   * The stored billing status.
   *
   * @phpstan-impure
   */
  private function billingStatus(Worklog $entry): ?string {
    return $this->load($entry)->get('billing_status')->value;
  }

  /**
   * The worklog freshly loaded.
   */
  private function load(Worklog $entry): Worklog {
    $fresh = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->loadUnchanged($entry->id());
    assert($fresh instanceof Worklog);
    return $fresh;
  }

  /**
   * Asserts the call is refused by the billing status guard.
   */
  private function assertGuarded(callable $call): void {
    try {
      $call();
      self::fail('Not refused.');
    }
    catch (\DomainException $error) {
      self::assertSame('Billing status changes only through its billing sheet.', $error->getMessage());
    }
  }

}
