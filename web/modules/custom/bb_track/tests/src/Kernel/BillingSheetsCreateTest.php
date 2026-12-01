<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Database;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\bb_track\BillingSheets;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Entity\Worklog;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Creating, numbering and changing billing sheets.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class BillingSheetsCreateTest extends WorkTimeTestBase {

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
    $this->installEntitySchema('bb_track_billing_sheet');
    // Noon UTC on New Year's Eve is already next year in the site timezone.
    $this->config('system.date')->set('timezone.default', 'Pacific/Auckland')->save();
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(strtotime('2026-12-31 12:00:00 UTC'));
    $time->method('getCurrentTime')->willReturn(strtotime('2026-12-31 12:00:00 UTC'));
    $this->container->set('datetime.time', $time);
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
   * A second active account of the fixture project.
   */
  private function otherAccount(): Account {
    return $this->container->get('bb_track.assignments')->saveAccount((int) $this->project->id(), ['name' => 'Other work']);
  }

  /**
   * Saves an hour of the peer on the fixture account.
   *
   * @param string $date
   *   The work date.
   * @param array<string, mixed> $values
   *   Overrides of `state`, `voided`, `project_id` or `account_id`.
   */
  private function worklog(string $date, array $values = []): Worklog {
    $entry = Worklog::create([
      'owner_user_id' => $this->peer->id(),
      'work_date' => $date,
      'timezone' => 'UTC',
      'duration_seconds' => 3600,
      'description' => 'Work',
      'state' => $values['state'] ?? 'recorded',
      'project_id' => $values['project_id'] ?? $this->project->id(),
      'account_id' => $values['account_id'] ?? $this->accountId,
    ]);
    assert($entry instanceof Worklog);
    LegacyWorklogFixture::save($entry);
    if (!empty($values['voided'])) {
      $this->container->get('database')->update('bb_track_worklog')
        ->fields(['voided' => 1])->condition('id', $entry->id())->execute();
      $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->resetCache([$entry->id()]);
    }
    return $entry;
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

  /**
   * Holds a WorkTimeMutation lock the way a parallel request would.
   *
   * @return callable
   *   Releases the lock.
   */
  private function holdLockAsAnotherRequest(string $key): callable {
    $database = $this->container->get('database');
    if ($database->driver() === 'mysql') {
      Database::addConnectionInfo('other_request', 'default', $database->getConnectionOptions());
      $other = Database::getConnection('default', 'other_request');
      self::assertSame(1, (int) $other->query('SELECT GET_LOCK(:key, 0)', [':key' => $key])->fetchField());
      return static fn() => $other->query('SELECT RELEASE_LOCK(:key)', [':key' => $key]);
    }
    $other = new DatabaseLockBackend($database);
    self::assertTrue($other->acquire($key));
    return static fn() => $other->release($key);
  }

}
