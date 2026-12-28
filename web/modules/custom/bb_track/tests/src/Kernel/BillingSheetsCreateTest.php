<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\LockContention;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Creating, numbering and changing billing sheets.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class BillingSheetsCreateTest extends WorkTimeTestBase {

  use BillingSheetFixtureTrait;
  use FeeFixtureTrait;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // A real lock, so a second holder can keep the account lock busy.
    $container->register('lock', DatabaseLockBackend::class)->addArgument(new Reference('database'));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installFees();
    // Noon UTC on New Year's Eve is already next year in the site timezone.
    $this->config('system.date')->set('timezone.default', 'Pacific/Auckland')->save();
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(strtotime('2026-12-31 12:00:00 UTC'));
    $time->method('getCurrentTime')->willReturn(strtotime('2026-12-31 12:00:00 UTC'));
    $this->container->set('datetime.time', $time);
    // Built with the real clock when setUp saved the account.
    $this->container->set('bb_track.account_fees', NULL);
  }

  /**
   * Numbers count up per workspace in the year of creation, site timezone.
   */
  public function testNumbersCountUpInTheCreationYear(): void {
    $this->worklog('2026-08-10');
    $this->worklog('2026-09-10');
    $first = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, 'August');
    $second = $this->sheets()->create($this->account(), '2026-09-01', '2026-09-30', NULL, NULL);
    self::assertSame('BS-2027-0001', $first->get('number')->value);
    self::assertSame('1', (string) $first->get('sequence')->value);
    self::assertSame('BS-2027-0002', $second->get('number')->value);
    self::assertSame('draft', $first->get('state')->value);
    self::assertSame('August', $first->get('note')->value);
    self::assertSame('2026-08-01', $first->get('period_from')->value);
    self::assertSame('2026-08-31', $first->get('period_to')->value);
    self::assertSame((int) $this->employee->id(), (int) $first->getOwnerId());
    self::assertSame((int) $this->fixtureWorkspace()->id(), (int) $first->get('workspace_id')->target_id);
  }

  /**
   * A second workspace numbers from one again, and both sheets validate.
   */
  public function testNumbersAreUniquePerWorkspace(): void {
    $types = $this->container->get('entity_type.manager');
    $owner = $this->employee->id();
    $workspace = $types->getStorage('bb_workspace')->create([
      'name' => 'Second',
      'slug' => 'second',
      'owner_user_id' => $owner,
    ]);
    $workspace->save();
    $group = $types->getStorage('bb_group')->create([
      'name' => 'Second customer',
      'workspace_id' => $workspace->id(),
      'owner_user_id' => $owner,
    ]);
    $group->save();
    $project = $types->getStorage('bb_project')->create([
      'name' => 'Second',
      'key' => 'SECOND',
      'group_id' => $group->id(),
      'owner_user_id' => $owner,
    ]);
    $project->save();
    $other = $this->container->get('bb_track.assignments')->defaultAccount((int) $project->id());
    assert($other instanceof Account);
    $this->worklog('2026-08-10');
    $this->worklog('2026-08-10', ['account_id' => $other->id(), 'project_id' => $project->id()]);
    $first = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    $second = $this->sheets()->create($other, '2026-08-01', '2026-08-31', NULL, NULL);
    self::assertSame('BS-2027-0001', $first->get('number')->value);
    self::assertSame('BS-2027-0001', $second->get('number')->value);
    self::assertCount(0, $first->validate());
    self::assertCount(0, $second->validate());
  }

  /**
   * Only open rows of the account and the inclusive period join the sheet.
   */
  public function testTakesOnlyOpenRowsOfTheAccountAndPeriod(): void {
    $start = $this->worklog('2026-08-01');
    $end = $this->worklog('2026-08-31');
    $elsewhere = $this->worklog('2026-08-15');
    $this->worklog('2026-08-10', ['state' => 'proposed']);
    $this->worklog('2026-08-10', ['state' => 'approved']);
    $this->worklog('2026-08-10', ['voided' => TRUE]);
    $this->worklog('2026-07-31');
    $this->worklog('2026-09-01');
    $this->worklog('2026-08-10', ['account_id' => $this->otherAccount()->id()]);
    $taken = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', [$elsewhere->uuid()], NULL);

    self::assertSame([(int) $start->id(), (int) $end->id()], $this->sheets()->openWorklogIds($this->accountId, '2026-08-01', '2026-08-31'));
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    self::assertSame([(int) $start->id(), (int) $end->id()], $this->members($sheet));
    self::assertSame([(int) $elsewhere->id()], $this->members($taken));
    self::assertSame([], $this->sheets()->openWorklogIds($this->accountId, '2026-08-01', '2026-08-31'));
  }

  /**
   * Non-billable time joins no sheet, neither by period nor by UUID.
   */
  public function testNonBillableTimeJoinsNoSheet(): void {
    $billable = $this->worklog('2026-08-04');
    $free = $this->worklog('2026-08-05');
    $this->makeNonBillable($free);
    try {
      $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', [$free->uuid()], NULL);
      self::fail('Not refused.');
    }
    catch (\InvalidArgumentException $error) {
      self::assertStringContainsString('is not open in this account and period', $error->getMessage());
    }
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    self::assertSame([(int) $billable->id()], $this->members($sheet));
    $this->expectException(\InvalidArgumentException::class);
    $this->sheets()->update($sheet, [$free->uuid()], [], NULL);
  }

  /**
   * Every refused create leaves no sheet and no linked worklog.
   */
  public function testRefusalsSaveNothing(): void {
    $proposed = $this->worklog('2026-08-10', ['state' => 'proposed']);
    $outside = $this->worklog('2026-09-10');
    $this->assertRefused('No open worklog', fn() => $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL));
    $this->worklog('2026-08-10');
    $of_other_account = $this->worklog('2026-08-10', ['account_id' => $this->otherAccount()->id()]);
    $this->assertRefused('is not open', fn() => $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', [$of_other_account->uuid()], NULL));
    $this->assertRefused('is not open', fn() => $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', [$proposed->uuid()], NULL));
    $this->assertRefused('is not open', fn() => $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', [$outside->uuid()], NULL));
    $this->assertRefused('is not open', fn() => $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', ['no-such-uuid'], NULL));
    $this->assertRefused('after its end', fn() => $this->sheets()->create($this->account(), '2026-08-31', '2026-08-01', NULL, NULL));
    $this->assertRefused('YYYY-MM-DD', fn() => $this->sheets()->create($this->account(), '2026-02-30', '2026-08-31', NULL, NULL));
    $this->assertRefused('2000 characters', fn() => $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, str_repeat('x', 2001)));

    $this->account()->set('billing_type', 'non_billable')->save();
    $this->assertRefused('non-billable', fn() => $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL));
    $this->account()->set('billing_type', 'time_material')->set('is_default', FALSE)->set('active', FALSE)->save();
    $this->assertRefused('archived', fn() => $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL));
  }

  /**
   * While another request holds the account lock, a create takes nothing.
   *
   * A kernel test runs one request, and the mutation lock is reentrant
   * within it, so the concurrent request is simulated by holding the
   * account lock from a second lock owner (a second connection on MySQL,
   * a second lock backend elsewhere), as a parallel create would.
   */
  public function testCreateWaitsForTheAccountLock(): void {
    $this->worklog('2026-08-10');
    $release = $this->holdLockAsAnotherRequest('bb_track:account:' . $this->accountId);
    $refusal = NULL;
    try {
      $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    }
    catch (\RuntimeException $error) {
      $refusal = $error->getMessage();
    }
    finally {
      $release();
    }
    self::assertSame('Time data is being changed. Refresh and retry.', $refusal);
    self::assertSame(0, $this->sheetCount());

    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    self::assertCount(1, $this->members($sheet));
    $this->assertRefused('No open worklog', fn() => $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL), 1);
  }

  /**
   * A draft gains open rows, loses its own rows and changes its note.
   */
  public function testUpdateChangesDraftsOnly(): void {
    $kept = $this->worklog('2026-08-10');
    $added = $this->worklog('2026-08-11');
    $proposed = $this->worklog('2026-08-12', ['state' => 'proposed']);
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', [$kept->uuid()], 'Old');

    $sheet = $this->sheets()->update($sheet, [$added->uuid()], [$kept->uuid()], 'New');
    self::assertSame([(int) $added->id()], $this->members($sheet));
    self::assertSame('New', $sheet->get('note')->value);
    self::assertSame([(int) $kept->id()], $this->sheets()->openWorklogIds($this->accountId, '2026-08-01', '2026-08-31'));
    $sheet = $this->sheets()->update($sheet, [], [], NULL);
    self::assertSame('New', $sheet->get('note')->value, 'A NULL note leaves it.');

    $this->assertRefused('is not open', fn() => $this->sheets()->update($sheet, [$proposed->uuid()], [], NULL), 1);
    $this->assertRefused('is not on this billing sheet', fn() => $this->sheets()->update($sheet, [], [$kept->uuid()], NULL), 1);
    $sheet->set('state', 'billed')->save();
    $this->assertRefused('Only a draft', fn() => $this->sheets()->update($sheet, [$kept->uuid()], [], 'Late'), 1);
    self::assertSame([(int) $added->id()], $this->members($sheet));
  }

  /**
   * Released fees and ended months need no worklog; anything else is refused.
   */
  public function testFeesWithoutWorklogs(): void {
    $fees = $this->container->get('bb_track.account_fees');
    $period = ['2026-12-01', '2026-12-31', NULL, NULL];
    $create = fn(string ...$keys) => $this->sheets()->create($this->account(), ...[...$period, array_values($keys)]);
    $this->assertRefused('no fee', fn() => $create('single'));

    // Already January in Auckland: December has ended.
    $fees->saveFees($this->account(), [
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'monthly',
      'fixed_fee' => '100',
      'month_first' => '2026-11',
    ], NULL);
    $this->assertRefused('not ended', fn() => $create('month:2027-01'));
    $this->assertRefused('no fee', fn() => $create('month:2026-10'));
    $this->assertRefused('No open worklog', fn() => $create());
    $sheet = $create('month:2026-11', 'month:2026-12', 'month:2026-12');
    self::assertSame(['month:2026-11', 'month:2026-12'], array_column($sheet->get('fees')->getValue(), 'value'));
    self::assertSame([], $this->members($sheet));
    $this->assertRefused('already on billing sheet', fn() => $create('month:2026-12'), 1);

    $sheet = $this->sheets()->update($sheet, [], [], NULL, [], ['month:2026-12']);
    self::assertSame(['month:2026-11'], array_column($sheet->get('fees')->getValue(), 'value'));
    $this->assertRefused('not on this billing sheet', fn() => $this->sheets()->update($sheet, [], [], NULL, [], [
      'month:2026-12',
    ]), 1);
    $this->sheets()->void($sheet);

    $fees->saveFees($this->account(), ['fee_kind' => 'single', 'fee_planned' => '2026-01-01'], NULL);
    $this->assertRefused('not released', fn() => $create('single'), 1);
    $fees->release($this->account(), 'single');
    $create('single');
    $this->assertRefused('already on billing sheet', fn() => $create('single'), 2);
  }

  /**
   * Open time proposes its own first and last day; taken time nothing.
   */
  public function testProposalOfOpenTime(): void {
    self::assertNull($this->sheets()->proposal($this->account()), 'Nothing recorded.');
    $this->worklog('2026-08-01', ['state' => 'approved']);
    self::assertNull($this->sheets()->proposal($this->account()), 'A sheet takes no approved time.');
    $this->worklog('2026-09-10');
    $this->worklog('2026-08-10');
    self::assertSame(['from' => '2026-08-10', 'to' => '2026-09-10', 'fees' => []], $this->sheets()->proposal($this->account()));

    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-09-30', NULL, NULL);
    self::assertNull($this->sheets()->proposal($this->account()), 'All of it is on a draft.');
    $this->sheets()->void($sheet);
    self::assertNotNull($this->sheets()->proposal($this->account()));
    $this->account()->set('billing_type', 'non_billable')->save();
    self::assertNull($this->sheets()->proposal($this->account()), 'Non-billable.');
    $this->account()->set('billing_type', 'time_material')->set('is_default', FALSE)->set('active', FALSE)->save();
    self::assertNull($this->sheets()->proposal($this->account()), 'Archived.');
  }

  /**
   * A fixed-fee account proposes its free due fees, and nothing without one.
   */
  public function testProposalOfFees(): void {
    $fees = $this->container->get('bb_track.account_fees');
    $proposal = function (): ?array {
      $read = $this->sheets()->proposal($this->account());
      return $read === NULL ? NULL : [$read['from'], $read['to'], array_keys($read['fees'])];
    };
    $fees->saveFees($this->account(), ['billing_type' => 'fixed_fee', 'fixed_fee' => '100'], NULL);
    $time = $this->worklog('2026-08-10');
    self::assertNull($proposal(), 'Time alone bills no fixed fee.');
    $fees->release($this->account(), 'single');
    self::assertSame(['2026-08-10', '2026-08-10', ['single']], $proposal());
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL, ['single']);
    self::assertNull($proposal(), 'The fee is on a draft.');
    $this->sheets()->void($sheet);
    $this->voidWorklog($time);
    self::assertSame(['2027-01-01', '2027-01-31', ['single']], $proposal(), 'Without open time the current month.');

    $fees->takeBack($this->account(), 'single');
    $fees->saveFees($this->account(), [
      'fee_kind' => 'monthly',
      'fixed_fee' => '100',
      'month_first' => '2026-11',
    ], NULL);
    $this->worklog('2026-08-11');
    self::assertSame(['2026-11-01', '2026-12-31', ['month:2026-11', 'month:2026-12']], $proposal(), 'The due months, not the open time.');
  }

  /**
   * Two requests bill the same fee: the second waits, then is refused.
   */
  public function testConcurrentCreatesBillOneFeeOnce(): void {
    $fees = $this->container->get('bb_track.account_fees');
    $fees->saveFees($this->account(), ['billing_type' => 'fixed_fee', 'fixed_fee' => '100'], NULL);
    $fees->release($this->account(), 'single');
    $create = fn() => $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL, ['single']);
    $release = $this->holdLockAsAnotherRequest('bb_track:account:' . $this->accountId);
    try {
      $create();
      self::fail('A second request billed while the first held the account.');
    }
    catch (LockContention) {
      self::assertSame(0, $this->sheetCount());
    }
    finally {
      $release();
    }
    // The first request committed its sheet after this one read the account.
    $this->sheetWithFees('draft', 'single');
    $this->assertRefused('already on billing sheet', $create, 1);
  }

  /**
   * A second active account of the fixture project.
   */
  private function otherAccount(): Account {
    return $this->container->get('bb_track.assignments')->saveAccount((int) $this->project->id(), ['name' => 'Other work']);
  }

  /**
   * The number of saved sheets.
   */
  private function sheetCount(): int {
    return (int) $this->container->get('entity_type.manager')->getStorage('bb_track_billing_sheet')->getQuery()
      ->accessCheck(FALSE)->count()->execute();
  }

  /**
   * Asserts the call is refused and no sheet or membership was added.
   */
  private function assertRefused(string $message, callable $call, int $sheets = 0): void {
    $linked = fn(): int => (int) $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->getQuery()
      ->accessCheck(FALSE)->exists('billing_sheet_id')->count()->execute();
    $before = $linked();
    try {
      $call();
      self::fail("Not refused: $message");
    }
    catch (\InvalidArgumentException $error) {
      self::assertStringContainsString($message, $error->getMessage());
    }
    self::assertSame($sheets, $this->sheetCount());
    self::assertSame($before, $linked());
  }

}
