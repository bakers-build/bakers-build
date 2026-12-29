<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel\Tool;

use Drupal\Tests\bb_track\Kernel\BillingAccountFixtureTrait;
use Drupal\Tests\bb_track\Kernel\BillingSheetFixtureTrait;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Statistics\Period\PeriodRange;
use Drupal\bb_track\WorklogSelection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Open, draft and billed hours per account and project, for billing managers.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class BillingHoursToolTest extends TimeToolTestBase {

  use BillingAccountFixtureTrait;
  use BillingSheetFixtureTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['bb_conductor', 'bb_comment', 'bb_thread', 'bb_run', 'bb_term', 'bb_track_billing_sheet'] as $type) {
      $this->installEntitySchema($type);
    }
  }

  /**
   * A lead reads each account's and project's split; no account has no uuid.
   */
  public function testLeadReadsHoursPerAccountAndProject(): void {
    $this->seed();
    $orphan = $this->container->get('entity_type.manager')->getStorage('bb_project')->create([
      'name' => 'Orphan',
      'key' => 'ORPH',
      'group_id' => $this->project->get('group_id')->target_id,
    ]);
    assert($orphan instanceof BbProjectInterface);
    $orphan->save();
    $this->archiveAccounts($orphan);
    $ticket = $this->container->get('entity_type.manager')->getStorage('bb_ticket')->create([
      'title' => 'Lost',
      'project_id' => $orphan->id(),
      'workflow' => 'bb_work',
    ]);
    $ticket->save();
    $this->container->get('entity_type.manager')->getStorage('bb_run')->create([
      'ticket_id' => $ticket->id(),
      'state' => 'running',
      'state_at_start' => 'working',
      'created' => strtotime('2026-08-10T12:00:00Z'),
      'tokens' => 500,
    ])->save();

    $accounts = array_column($this->hours(), NULL, 'name');
    $account = $accounts['Project work'];
    self::assertSame($this->account()->uuid(), $account['uuid']);
    $sums = array_intersect_key($account, ['hours' => 0, 'open' => 0, 'draft' => 0, 'billed' => 0]);
    self::assertSame(['hours' => 13800, 'open' => 4800, 'draft' => 1800, 'billed' => 7200], $sums);
    $project = [
      'uuid' => $this->project->uuid(),
      'name' => 'Work',
      'hours' => 13800,
      'open' => 4800,
      'draft' => 1800,
      'billed' => 7200,
    ];
    self::assertSame([$project], $account['projects']);
    $none = $accounts['No billing account'];
    self::assertSame([NULL, 0, NULL], [$none['uuid'], $none['hours'], $none['external_id']]);
    self::assertSame($orphan->uuid(), $none['projects'][0]['uuid']);

    $only = $this->hours(['project' => $this->project->uuid()]);
    self::assertSame(['Project work'], array_column($only, 'name'));
  }

  /**
   * Time on a non-billable account is in the hours and never open.
   */
  public function testNonBillableAccountHasNoOpenHours(): void {
    $this->container->get('bb_track.assignments')->saveAccount((int) $this->project->id(), [
      'name' => 'Project work',
      'billing_type' => 'non_billable',
    ], (int) $this->account()->id());
    $this->worklog('2026-08-03', ['seconds' => 3600]);
    $account = $this->hours()[0];
    self::assertSame([3600, 0], [$account['hours'], $account['open']]);
    self::assertSame([3600, 0], [$account['projects'][0]['hours'], $account['projects'][0]['open']]);
  }

  /**
   * A contributor, another workspace's lead and foreign projects get nothing.
   */
  public function testOthersAreRefused(): void {
    $this->seed();
    $input = ['workspace' => $this->fixtureWorkspace()->uuid(), 'from' => '2026-08-01', 'to' => '2026-08-31'];
    $foreign = $this->createUser([], 'foreign');
    $second = $this->container->get('entity_type.manager')->getStorage('bb_workspace')->create([
      'name' => 'Second',
      'slug' => 'second',
      'owner_user_id' => $foreign->id(),
    ]);
    $second->save();
    $this->addMembership($second, $foreign, ['lead']);
    foreach ([$this->peer, $foreign] as $user) {
      $this->as($user);
      $this->assertFailure($this->runTool('bakers_billing_hours', $input), 'Workspace not found.');
    }
    $this->as($foreign);
    $foreign_project = ['workspace' => $second->uuid(), 'project' => $this->project->uuid()] + $input;
    $this->assertFailure($this->runTool('bakers_billing_hours', $foreign_project), 'Workspace not found.');
    $this->as($this->employee);
    $this->assertFailure($this->runTool('bakers_billing_hours', ['workspace' => '00000000-0000-4000-8000-000000000000'] + $input), 'Workspace not found.');
    // Another person's private project of this workspace does not exist here.
    $private = $this->container->get('entity_type.manager')->getStorage('bb_project')->create([
      'name' => 'Secret',
      'key' => 'SECRET',
      'group_id' => $this->project->get('group_id')->target_id,
      'owner_user_id' => $foreign->id(),
    ]);
    $private->save();
    $this->assertFailure($this->runTool('bakers_billing_hours', ['project' => $private->uuid()] + $input), 'Workspace not found.');
    $this->assertFailure($this->runTool('bakers_billing_hours', ['from' => '2026-09-01'] + $input), 'From must not be after to.');
  }

  /**
   * The report, both tools and the calendar filter agree on one fixture.
   */
  public function testSameFixtureSameTotals(): void {
    $this->seed();
    $report = $this->container->get('bb_track.billing_report')->build(
      $this->fixtureWorkspace(),
      new PeriodRange('custom', '2026-08-01', '2026-08-31', 'August 2026', 'day', FALSE),
      [],
      'account',
    );
    $tool = $this->hours()[0];
    $range = ['account' => $this->account()->uuid(), 'from' => '2026-08-01', 'to' => '2026-08-31', 'limit' => 100];
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog');
    foreach (['open' => 4800, 'draft' => 1800, 'billed' => 7200] as $status => $seconds) {
      self::assertSame($seconds, $report[0][$status], "report $status");
      self::assertSame($seconds, $tool[$status], "bakers_billing_hours $status");
      $listed = $this->outputs($this->runTool('bakers_worklog_billing_list', $range + ['status' => $status]))['worklogs'];
      self::assertSame($seconds, array_sum(array_column($listed, 'seconds')), "bakers_worklog_billing_list $status");
      $selection = new WorklogSelection(
        TRUE,
        'workspace',
        'week',
        '2026-08-03',
        '2026-08-01',
        '2026-09-01',
        '2026-08-03',
        '2026-08-10',
        NULL,
        NULL,
        NULL,
        (int) $this->employee->id(),
        ['owners' => NULL, 'projects' => NULL],
        ['projects' => [], 'tickets' => [], 'people' => []],
        NULL,
        $status,
      );
      $query = $storage->getAggregateQuery()->accessCheck(FALSE)->condition('work_date', ['2026-08-01', '2026-08-31'], 'BETWEEN');
      foreach ($selection->conditions() as [$field, $value, $operator]) {
        $query->condition($field, $value, $operator);
      }
      $sum = $query->aggregate('duration_seconds', 'SUM')->execute();
      self::assertSame($seconds, (int) $sum[0]['duration_seconds_sum'], "calendar $status");
    }
  }

  /**
   * Open, approved, draft, billed, voided and proposed time of the peer.
   */
  private function seed(): void {
    $this->worklog('2026-08-03', ['seconds' => 3600]);
    $this->worklog('2026-08-04', ['seconds' => 1200, 'state' => 'approved']);
    $draft = $this->worklog('2026-08-05', ['seconds' => 1800]);
    $billed = $this->worklog('2026-08-06', ['seconds' => 7200]);
    $this->worklog('2026-08-07', ['seconds' => 900, 'voided' => TRUE]);
    $this->worklog('2026-08-08', ['seconds' => 600, 'state' => 'proposed']);
    $this->sheets()->bill($this->sheets()->create($this->account(), '2026-08-06', '2026-08-06', [$billed->uuid()], NULL), 'INV-1');
    $this->sheets()->create($this->account(), '2026-08-05', '2026-08-05', [$draft->uuid()], NULL);
  }

  /**
   * The tool's accounts for August 2026 in the fixture workspace.
   *
   * @param array<string, string> $values
   *   Further inputs.
   *
   * @return list<array<string, mixed>>
   *   The accounts.
   */
  private function hours(array $values = []): array {
    $input = $values + ['workspace' => $this->fixtureWorkspace()->uuid(), 'from' => '2026-08-01', 'to' => '2026-08-31'];
    return $this->outputs($this->runTool('bakers_billing_hours', $input))['accounts'];
  }

}
