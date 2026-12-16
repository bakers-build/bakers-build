<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel\Tool;

use Drupal\Tests\bb_track\Kernel\LegacyWorklogFixture;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_track\Entity\Worklog;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A team member reads the booked time of everyone on their projects only.
 *
 * One workspace holds groups A and B, each with a team and a project of two
 * tickets. People p1 and p2 log recorded, approved, proposed and voided time
 * on both projects. The reporter is a member of team A only.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class WorklogReportToolTest extends TimeToolTestBase {

  private const PERIOD = ['from' => '2026-12-01', 'to' => '2026-12-31'];

  /**
   * Fixture projects keyed A, B and private.
   *
   * @var array<string, \Drupal\bb_core\Entity\BbProjectInterface>
   */
  private array $projects = [];

  /**
   * Fixture tickets keyed by project key and number, e.g. A1.
   *
   * @var array<string, \Drupal\bb_core\Entity\BbTicketInterface>
   */
  private array $tickets = [];

  /**
   * Fixture users keyed p1, p2, reporter and outsider.
   *
   * @var array<string, \Drupal\user\UserInterface>
   */
  private array $people = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $types = $this->container->get('entity_type.manager');
    $workspace = $this->fixtureWorkspace();
    $permissions = ['record own worklog', 'view bb_project', 'view bb_ticket', 'view bb_group'];
    foreach (['p1', 'p2', 'reporter', 'outsider'] as $name) {
      $user = $this->createUser($permissions, $name);
      assert($user instanceof UserInterface);
      $this->addMembership($workspace, $user, ['contributor']);
      $this->people[$name] = $user;
    }
    foreach (['A', 'B'] as $key) {
      $team = $types->getStorage('bb_team')->create([
        'name' => "Team $key",
        'workspace_id' => $workspace->id(),
        'owner_user_id' => $this->employee->id(),
      ]);
      $team->save();
      $this->addMembership($team, $this->people['p1']);
      $this->addMembership($team, $this->people['p2']);
      if ($key === 'A') {
        $this->addMembership($team, $this->people['reporter']);
      }
      $group = $types->getStorage('bb_group')->create([
        'name' => "Group $key",
        'workspace_id' => $workspace->id(),
        'owner_user_id' => $this->employee->id(),
      ]);
      $group->save();
      $this->projects[$key] = $this->project("REP$key", ['teams' => [$team->id()], 'group_id' => $group->id()]);
      foreach ([1, 2] as $n) {
        $ticket = $types->getStorage('bb_ticket')->create([
          'title' => "Ticket $key$n",
          'project_id' => $this->projects[$key]->id(),
          'workflow' => 'bb_work',
        ]);
        $ticket->save();
        assert($ticket instanceof BbTicketInterface);
        $this->tickets["$key$n"] = $ticket;
      }
    }
    $this->projects['private'] = $this->project('REPPRIV', ['group_id' => $this->projects['A']->get('group_id')->target_id]);
    $seconds = ['A' => 600, 'B' => 60];
    $day = 1;
    foreach (['A', 'B'] as $key) {
      foreach (['p1', 'p2'] as $i => $person) {
        $base = $seconds[$key] * ($i + 1);
        $this->entry($person, "{$key}1", 'recorded', $base, $day++);
        $this->entry($person, "{$key}2", 'approved', $base * 2, $day++);
        $this->entry($person, "{$key}1", 'proposed', $base * 4, $day++);
        $this->entry($person, "{$key}2", 'recorded', $base * 8, $day++, TRUE);
      }
    }
    $this->container->get('cache.static')->deleteAll();
  }

  /**
   * T1, AC1/3/7: exactly group A's booked worklogs, least data per row.
   */
  public function testMemberReadsBookedTimeOfOwnProjects(): void {
    $this->container->get('current_user')->setAccount($this->people['reporter']);
    $readable = $this->outputs($this->runTool('bakers_project_list', []))['projects'];
    self::assertContains('REPA', array_column($readable, 'key'));
    self::assertNotContains('REPB', array_column($readable, 'key'));

    $outputs = $this->reportAs('reporter', self::PERIOD);

    self::assertSame(['worklogs', 'next_offset'], array_keys($outputs));
    self::assertNull($outputs['next_offset']);
    $p1 = $this->people['p1']->uuid();
    $p2 = $this->people['p2']->uuid();
    $a1 = $this->tickets['A1']->get('identifier')->value;
    $a2 = $this->tickets['A2']->get('identifier')->value;
    self::assertSame([
      "$a1 $p1" => 600,
      "$a2 $p1" => 1200,
      "$a1 $p2" => 1200,
      "$a2 $p2" => 2400,
    ], $this->secondsByTicketAndPerson($outputs['worklogs']));
    self::assertSame(['recorded', 'approved', 'recorded', 'approved'], array_column($outputs['worklogs'], 'state'));
    $row = $outputs['worklogs'][0];
    self::assertSame(['id', 'date', 'seconds', 'state', 'project', 'ticket', 'person'], array_keys($row));
    self::assertSame('2026-12-01', $row['date']);
    self::assertSame([
      'uuid' => $this->projects['A']->uuid(),
      'key' => 'REPA',
      'name' => 'Project REPA',
    ], $row['project']);
    self::assertSame([
      'uuid' => $this->tickets['A1']->uuid(),
      'identifier' => $a1,
      'title' => 'Ticket A1',
    ], $row['ticket']);
    self::assertSame(['uuid' => $p1, 'name' => 'p1'], $row['person']);
  }

  /**
   * T2, AC2: group B, private and unknown projects fail alike.
   */
  public function testForeignProjectsAreRefusedAlike(): void {
    foreach ([
      $this->projects['B']->uuid(),
      $this->projects['private']->uuid(),
      '00000000-0000-4000-8000-000000000000',
      'REPB',
    ] as $project) {
      $this->container->get('current_user')->setAccount($this->people['reporter']);
      $result = $this->runTool('bakers_worklog_report', ['project' => $project] + self::PERIOD);
      self::assertFalse($result->isSuccess(), $project);
      self::assertSame("Invalid input: Project $project does not exist or is not readable.", (string) $result->getMessage());
      self::assertArrayNotHasKey('worklogs', $result->getContextValues());
    }
  }

  /**
   * T3, AC2: an explicit readable project narrows to the same rows.
   */
  public function testExplicitReadableProject(): void {
    $all = $this->reportAs('reporter', self::PERIOD);
    self::assertSame($all, $this->reportAs('reporter', ['project' => 'REPA'] + self::PERIOD));
  }

  /**
   * T4, AC4: a caller who reads no project gets an empty page.
   */
  public function testCallerWithoutProjectsGetsEmptyPage(): void {
    self::assertSame(['worklogs' => [], 'next_offset' => NULL], $this->reportAs('outsider', self::PERIOD));
  }

  /**
   * T5, AC5: pages by date then id; invalid periods and pages are refused.
   */
  public function testPagingAndInvalidInputs(): void {
    $all = $this->reportAs('reporter', self::PERIOD)['worklogs'];
    $first = $this->reportAs('reporter', ['limit' => 2] + self::PERIOD);
    self::assertSame(2, $first['next_offset']);
    $second = $this->reportAs('reporter', ['limit' => 2, 'offset' => 2] + self::PERIOD);
    self::assertNull($second['next_offset']);
    self::assertSame($all, array_merge($first['worklogs'], $second['worklogs']));
    self::assertSame(['2026-12-01', '2026-12-02', '2026-12-05', '2026-12-06'], array_column($all, 'date'));
    // The period bounds are inclusive.
    self::assertCount(2, $this->reportAs('reporter', ['from' => '2026-12-02', 'to' => '2026-12-05'])['worklogs']);

    foreach ([
      ['from' => '2026-12-02', 'to' => '2026-12-01'],
      ['from' => '2026-01-01', 'to' => '2027-01-14'],
      ['limit' => 51] + self::PERIOD,
    ] as $values) {
      $this->container->get('current_user')->setAccount($this->people['reporter']);
      self::assertFalse($this->runTool('bakers_worklog_report', $values)->isSuccess(), print_r($values, TRUE));
    }
  }

  /**
   * Runs the report as a fixture user and returns its outputs.
   *
   * @param string $user
   *   The fixture user key.
   * @param array<string, mixed> $values
   *   Input values.
   *
   * @return array<string, mixed>
   *   Outputs keyed by name.
   */
  private function reportAs(string $user, array $values): array {
    $this->container->get('current_user')->setAccount($this->people[$user]);
    return $this->outputs($this->runTool('bakers_worklog_report', $values));
  }

  /**
   * Sums seconds per "ticket identifier, person uuid".
   *
   * @param list<array<string, mixed>> $rows
   *   Worklog rows.
   *
   * @return array<string, int>
   *   Seconds keyed by ticket identifier and person uuid.
   */
  private function secondsByTicketAndPerson(array $rows): array {
    $sums = [];
    foreach ($rows as $row) {
      $key = $row['ticket']['identifier'] . ' ' . $row['person']['uuid'];
      $sums[$key] = ($sums[$key] ?? 0) + $row['seconds'];
    }
    return $sums;
  }

  /**
   * Creates a project in the fixture workspace.
   *
   * @param string $key
   *   The project key.
   * @param array<string, mixed> $values
   *   Further field values.
   */
  private function project(string $key, array $values): BbProjectInterface {
    $project = $this->container->get('entity_type.manager')->getStorage('bb_project')->create([
      'name' => "Project $key",
      'key' => $key,
      'owner_user_id' => $this->employee->id(),
    ] + $values);
    $project->save();
    assert($project instanceof BbProjectInterface);
    return $project;
  }

  /**
   * Stores one worklog on a fixture ticket's project in December 2026.
   */
  private function entry(string $person, string $ticket, string $state, int $seconds, int $day, bool $voided = FALSE): void {
    $entry = Worklog::create([
      'owner_user_id' => $this->people[$person]->id(),
      'work_date' => sprintf('2026-12-%02d', $day),
      'timezone' => 'UTC',
      'duration_seconds' => $seconds,
      'description' => 'Work',
      'derivation' => 'manual',
      'state' => $state,
      'project_id' => $this->tickets[$ticket]->get('project_id')->target_id,
      'ticket_id' => $this->tickets[$ticket]->id(),
    ]);
    assert($entry instanceof Worklog);
    LegacyWorklogFixture::save($entry);
    if ($voided) {
      \Drupal::database()->update('bb_track_worklog')->fields(['voided' => 1])->condition('id', $entry->id())->execute();
    }
  }

}
