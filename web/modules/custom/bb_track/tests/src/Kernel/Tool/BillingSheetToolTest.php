<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel\Tool;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\bb_track\Kernel\BillingSheetFixtureTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The billing sheet tools: a lead manages, everyone else finds nothing.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class BillingSheetToolTest extends TimeToolTestBase {

  use BillingSheetFixtureTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_track_billing_sheet');
  }

  /**
   * A lead creates, updates, reads, lists, bills and voids a sheet.
   */
  public function testLeadRunsTheLifecycle(): void {
    $account = $this->account()->uuid();
    $period = ['account' => $account, 'from' => '2026-08-01', 'to' => '2026-08-15'];
    $kept = $this->worklog('2026-08-03', ['seconds' => 5400, 'description' => 'Build']);
    $dropped = $this->worklog('2026-08-04');
    $late = $this->worklog('2026-08-20');
    $created = $this->outputs($this->runTool('bakers_billing_sheet_create', $period + ['note' => 'August']))['sheet'];
    $uuid = $created['uuid'];
    self::assertSame('draft', $created['state']);
    self::assertSame('August', $created['note']);
    self::assertSame(9000, $created['totals']['seconds']);
    self::assertSame($account, $created['account']['uuid']);
    self::assertMatchesRegularExpression('/^BS-\d{4}-0001$/', $created['number']);

    $remove = ['sheet' => $uuid, 'remove' => [$dropped->uuid()], 'note' => 'Changed'];
    $updated = $this->outputs($this->runTool('bakers_billing_sheet_update', $remove))['sheet'];
    self::assertSame('Changed', $updated['note']);
    self::assertSame(5400, $updated['totals']['seconds']);
    $add = ['sheet' => $uuid, 'add' => [$dropped->uuid()]];
    $added = $this->outputs($this->runTool('bakers_billing_sheet_update', $add))['sheet'];
    self::assertSame(9000, $added['totals']['seconds']);
    $read = $this->outputs($this->runTool('bakers_billing_sheet_read', ['sheet' => $uuid]))['sheet'];
    self::assertSame($added, $read);

    $list = $this->outputs($this->runTool('bakers_billing_sheet_list', ['account' => $account, 'state' => 'draft']));
    self::assertSame(1, $list['total']);
    self::assertNull($list['next_offset']);
    self::assertSame($uuid, $list['sheets'][0]['uuid']);
    self::assertSame(9000, $list['sheets'][0]['seconds']);
    $scope = ['workspace' => $this->fixtureWorkspace()->uuid(), 'state' => 'billed'];
    self::assertSame([], $this->outputs($this->runTool('bakers_billing_sheet_list', $scope))['sheets']);

    $blank = ['sheet' => $uuid, 'external_reference' => '  '];
    $this->assertFailure($this->runTool('bakers_billing_sheet_bill', $blank), 'external reference');
    $bill = ['sheet' => $uuid, 'external_reference' => 'INV-1'];
    $billed = $this->outputs($this->runTool('bakers_billing_sheet_bill', $bill))['sheet'];
    self::assertSame('billed', $billed['state']);
    self::assertSame('INV-1', $billed['external_reference']);
    $this->assertFailure($this->runTool('bakers_billing_sheet_update', ['sheet' => $uuid, 'note' => 'x']), 'draft');

    $void = ['sheet' => $uuid];
    self::assertSame('voided', $this->outputs($this->runTool('bakers_billing_sheet_void', $void))['sheet']['state']);
    $this->assertFailure($this->runTool('bakers_billing_sheet_void', $void), 'already voided');
    $range = ['account' => $account, 'from' => '2026-08-01', 'to' => '2026-08-31'];
    $open = $this->outputs($this->runTool('bakers_worklog_billing_list', $range));
    self::assertCount(3, $open['worklogs']);
    self::assertSame($kept->uuid(), $open['worklogs'][0]['id']);
    self::assertSame($late->uuid(), $open['worklogs'][2]['id']);
    $empty = ['account' => $account, 'from' => '2026-09-01', 'to' => '2026-09-30'];
    $this->assertFailure($this->runTool('bakers_billing_sheet_create', $empty), 'No open worklog');
  }

  /**
   * A contributor, a lead elsewhere and an unknown UUID see no sheet or row.
   */
  public function testOthersFindNothing(): void {
    $this->worklog('2026-08-03');
    $account = $this->account()->uuid();
    $range = ['account' => $account, 'from' => '2026-08-01', 'to' => '2026-08-31'];
    $sheet = $this->outputs($this->runTool('bakers_billing_sheet_create', $range))['sheet']['uuid'];
    $workspace = $this->fixtureWorkspace()->uuid();
    $no_sheet = 'Billing sheet not found.';
    $no_account = 'Billing account not found.';
    $calls = [
      ['bakers_billing_sheet_create', $range, $no_account],
      ['bakers_billing_sheet_update', ['sheet' => $sheet, 'note' => 'x'], $no_sheet],
      ['bakers_billing_sheet_read', ['sheet' => $sheet], $no_sheet],
      ['bakers_billing_sheet_list', ['workspace' => $workspace], $no_sheet],
      ['bakers_billing_sheet_list', ['account' => $account], $no_account],
      ['bakers_billing_sheet_bill', ['sheet' => $sheet, 'external_reference' => 'X'], $no_sheet],
      ['bakers_billing_sheet_void', ['sheet' => $sheet], $no_sheet],
      ['bakers_worklog_billing_list', $range, $no_account],
    ];
    $foreign = $this->createUser([], 'foreign');
    assert($foreign instanceof UserInterface);
    $second = $this->container->get('entity_type.manager')->getStorage('bb_workspace')->create([
      'name' => 'Second',
      'slug' => 'second',
      'owner_user_id' => $foreign->id(),
    ]);
    $second->save();
    $this->addMembership($second, $foreign, ['lead']);
    foreach ([$this->peer, $foreign] as $user) {
      $this->as($user);
      foreach ($calls as [$tool, $input, $message]) {
        $this->assertFailure($this->runTool($tool, $input), $message);
      }
    }
    $this->as($this->employee);
    $unknown = '00000000-0000-4000-8000-000000000000';
    $this->assertFailure($this->runTool('bakers_billing_sheet_read', ['sheet' => $unknown]), $no_sheet);
    $this->assertFailure($this->runTool('bakers_billing_sheet_create', ['account' => $unknown] + $range), $no_account);
    $this->assertFailure($this->runTool('bakers_billing_sheet_list', []), 'Give a workspace');
    // Nothing changed: the sheet is still a draft.
    $read = $this->outputs($this->runTool('bakers_billing_sheet_read', ['sheet' => $sheet]));
    self::assertSame('draft', $read['sheet']['state']);
  }

  /**
   * Open, billed and all rows with person, ticket and sheet number, paged.
   */
  public function testWorklogBillingListFiltersAndPages(): void {
    // Person names must be display names, not account names.
    $this->enableModules(['bb_display_name_test']);
    $account = $this->account()->uuid();
    $ticket = $this->container->get('entity_type.manager')->getStorage('bb_ticket')->create([
      'title' => 'Fix it',
      'project_id' => $this->project->id(),
      'workflow' => 'bb_work',
    ]);
    $ticket->save();
    assert($ticket instanceof ContentEntityInterface);
    $billed = $this->worklog('2026-08-03', ['ticket_id' => $ticket->id(), 'description' => 'Fixing']);
    $draft = $this->worklog('2026-08-04');
    $this->worklog('2026-08-05');
    $this->worklog('2026-08-06', ['voided' => TRUE]);
    $this->worklog('2026-08-07', ['state' => 'proposed']);
    $this->worklog('2026-09-01');
    $one = $this->sheets()->create($this->account(), '2026-08-03', '2026-08-03', [$billed->uuid()], NULL);
    $this->sheets()->bill($one, 'INV-1');
    $two = $this->sheets()->create($this->account(), '2026-08-04', '2026-08-04', [$draft->uuid()], NULL);
    $range = ['account' => $account, 'from' => '2026-08-01', 'to' => '2026-08-31'];

    $open = $this->outputs($this->runTool('bakers_worklog_billing_list', $range));
    self::assertSame(['2026-08-05'], array_column($open['worklogs'], 'date'));
    self::assertNull($open['worklogs'][0]['sheet']);
    self::assertNull($open['worklogs'][0]['ticket']);
    $only = $this->outputs($this->runTool('bakers_worklog_billing_list', $range + ['status' => 'billed']))['worklogs'];
    self::assertSame([$billed->uuid()], array_column($only, 'id'));
    self::assertSame($one->get('number')->value, $only[0]['sheet']);
    self::assertSame(['uid' => (int) $this->peer->id(), 'name' => 'Display peer'], $only[0]['person']);
    self::assertSame(['identifier' => $ticket->get('identifier')->value, 'title' => 'Fix it'], $only[0]['ticket']);
    self::assertSame('Fixing', $only[0]['description']);
    self::assertSame(3600, $only[0]['seconds']);

    $all = $range + ['status' => 'all', 'limit' => 2];
    $first = $this->outputs($this->runTool('bakers_worklog_billing_list', $all));
    self::assertSame(['2026-08-03', '2026-08-04'], array_column($first['worklogs'], 'date'));
    $numbers = [$one->get('number')->value, $two->get('number')->value];
    self::assertSame($numbers, array_column($first['worklogs'], 'sheet'));
    self::assertSame(2, $first['next_offset']);
    $last = $this->outputs($this->runTool('bakers_worklog_billing_list', $all + ['offset' => 2]));
    self::assertSame(['2026-08-05'], array_column($last['worklogs'], 'date'));
    self::assertNull($last['next_offset']);
    $this->assertFailure($this->runTool('bakers_worklog_billing_list', $range + ['status' => 'x']), 'open, draft, billed or all');
  }

  /**
   * Draft is its own status; approved time is open; rows carry both states.
   */
  public function testWorklogBillingListFiltersByStatus(): void {
    $open = $this->worklog('2026-08-03');
    $approved = $this->worklog('2026-08-04', ['state' => 'approved']);
    $draft = $this->worklog('2026-08-05');
    $this->worklog('2026-08-06', ['state' => 'proposed']);
    $this->sheets()->create($this->account(), '2026-08-05', '2026-08-05', [$draft->uuid()], NULL);
    $range = ['account' => $this->account()->uuid(), 'from' => '2026-08-01', 'to' => '2026-08-31'];
    $listed = fn(string $status): array => $this->outputs($this->runTool('bakers_worklog_billing_list', $range + ['status' => $status]))['worklogs'];
    self::assertSame([$open->uuid(), $approved->uuid()], array_column($listed('open'), 'id'));
    self::assertSame(['recorded', 'approved'], array_column($listed('open'), 'state'));
    self::assertSame(['open', 'open'], array_column($listed('open'), 'billing_status'));
    $drafts = $listed('draft');
    self::assertSame([$draft->uuid()], array_column($drafts, 'id'));
    self::assertSame('draft', $drafts[0]['billing_status']);
    self::assertSame([], $listed('billed'));
  }

  /**
   * Runs the following tools as the user.
   */
  private function as(AccountInterface $user): void {
    $this->container->get('current_user')->setAccount($user);
  }

}
