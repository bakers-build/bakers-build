<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel\Tool;

use Drupal\Tests\bb_track\Kernel\TeamWorldTrait;
use Drupal\bb_track\Entity\Submission;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A team lead reads per-member, per-day time totals of the led team only.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class TeamTimeStatusToolTest extends TimeToolTestBase {

  use TeamWorldTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createTeamWorld();
  }

  /**
   * Runs the tool as a team-world user.
   *
   * @param string $user
   *   The team-world user key.
   * @param array<string, mixed> $values
   *   Input values.
   *
   * @return \Drupal\tool\FormattedToolResultInterface
   *   The result.
   */
  private function statusAs(string $user, array $values) {
    $this->container->get('current_user')->setAccount($this->world[$user]);
    return $this->runTool('bakers_team_time_status', $values);
  }

  /**
   * Members keyed by uuid.
   *
   * @param array<string, mixed> $outputs
   *   The tool outputs.
   *
   * @return array<string, array<string, mixed>>
   *   Member rows keyed by uuid.
   */
  private function byUuid(array $outputs): array {
    return array_column($outputs['members'], NULL, 'uuid');
  }

  /**
   * The lead sees active members' totals, counted on the team workspace only.
   */
  public function testLeadReadsTeamTotals(): void {
    $w = $this->world;
    $this->container->get('current_user')->setAccount($w['M']);
    \Drupal::service('bb_track.settings')->saveSchedule([0, 28800, 28800, 28800, 28800, 28800, 28800], NULL);
    $submission = Submission::create(['state' => 'proposed']);
    $submission->save();
    $this->teamEntry('M', 'P1', ['work_date' => '2026-12-08', 'duration_seconds' => 3600]);
    $this->teamEntry('M', 'P1', ['work_date' => '2026-12-01', 'duration_seconds' => 1800]);
    $this->teamEntry('M', 'P2', ['work_date' => '2026-12-08', 'duration_seconds' => 7200]);
    $this->teamEntry('M', 'P1', ['work_date' => '2026-12-09', 'duration_seconds' => 600]);
    $this->teamEntry('M', 'P1', [
      'work_date' => '2026-12-08',
      'duration_seconds' => 900,
      'state' => 'proposed',
      'submission_id' => $submission->id(),
    ]);
    $this->teamEntry('M', 'P1', ['work_date' => '2026-12-07', 'duration_seconds' => 500, 'voided' => TRUE]);
    // Proposed time never counts as recorded, so L keeps no recorded date.
    $this->teamEntry('L', 'P1', ['work_date' => '2026-12-07', 'duration_seconds' => 600, 'state' => 'proposed']);
    $blocked = $this->createUser([], 'blocked-account');
    self::assertInstanceOf(UserInterface::class, $blocked);
    $this->addMembership($w['T1'], $blocked);
    $blocked->block()->save();

    $range = ['from' => '2026-12-07', 'to' => '2026-12-08'];
    $outputs = $this->outputs($this->statusAs('L', ['team' => $w['T1']->uuid()] + $range));

    self::assertSame(['members'], array_keys($outputs));
    self::assertSame(
      [$w['L']->uuid(), $w['M']->uuid(), $w['O']->uuid(), $w['WL']->uuid()],
      array_column($outputs['members'], 'uuid'),
    );
    $members = $this->byUuid($outputs);
    $m = $members[$w['M']->uuid()];
    self::assertSame('member-m', $m['name']);
    self::assertSame(1, $m['open_submissions']);
    self::assertSame('2026-12-08', $m['last_recorded_date']);
    self::assertSame([
      ['work_date' => '2026-12-07', 'schedule_seconds' => 0, 'recorded_seconds' => 0, 'proposed_seconds' => 0],
      ['work_date' => '2026-12-08', 'schedule_seconds' => 28800, 'recorded_seconds' => 3600, 'proposed_seconds' => 900],
    ], $m['days']);
    $l = $members[$w['L']->uuid()];
    self::assertNull($l['last_recorded_date']);
    self::assertSame(0, $l['open_submissions']);
    self::assertSame([NULL, NULL], array_column($l['days'], 'schedule_seconds'));
    self::assertSame([600, 0], array_column($l['days'], 'proposed_seconds'));
    self::assertSame([0, 0], array_column($l['days'], 'recorded_seconds'));
    foreach ($outputs['members'] as $member) {
      self::assertSame(['uuid', 'name', 'full_name', 'open_submissions', 'last_recorded_date', 'days'], array_keys($member));
      foreach ($member['days'] as $day) {
        self::assertSame(['work_date', 'schedule_seconds', 'recorded_seconds', 'proposed_seconds'], array_keys($day));
      }
    }
  }

  /**
   * Members, workspace leads, other teams' leads and unknown teams get nothing.
   */
  public function testNonLeadsAreRefused(): void {
    $w = $this->world;
    $this->addMembership($w['T2'], $w['M2'], ['lead']);
    $this->container->get('bb_track.worklog_scope')->reset();
    $range = ['from' => '2026-12-08', 'to' => '2026-12-08'];
    $cases = [
      ['M', $w['T1']->uuid()],
      ['WL', $w['T1']->uuid()],
      ['M2', $w['T1']->uuid()],
      ['L', $w['T2']->uuid()],
      ['L', '00000000-0000-4000-8000-000000000000'],
      ['L', ''],
    ];
    foreach ($cases as [$user, $team]) {
      $result = $this->statusAs($user, ['team' => $team] + $range);
      $this->assertFailure($result, 'does not exist or you do not lead it');
      self::assertArrayNotHasKey('members', $result->getContextValues());
    }
  }

  /**
   * Reversed, oversized, impossible and malformed ranges are refused.
   */
  public function testInvalidRanges(): void {
    $team = $this->world['T1']->uuid();
    foreach ([
      ['2026-12-08', '2026-12-07'],
      ['2026-12-01', '2027-01-01'],
      ['2026-02-30', '2026-03-01'],
      ['12/08/2026', '2026-12-09'],
    ] as [$from, $to]) {
      self::assertFalse($this->statusAs('L', ['team' => $team, 'from' => $from, 'to' => $to])->isSuccess(), "$from..$to");
    }
    $month = $this->outputs($this->statusAs('L', ['team' => $team, 'from' => '2026-12-01', 'to' => '2026-12-31']));
    self::assertCount(31, $month['members'][0]['days']);
    $day = $this->outputs($this->statusAs('L', ['team' => $team, 'from' => '2026-12-08', 'to' => '2026-12-08']));
    self::assertCount(1, $day['members'][0]['days']);
  }

  /**
   * A team whose workspace has no projects lists members with zero totals.
   */
  public function testTeamWithoutProjects(): void {
    $w = $this->world;
    $types = $this->container->get('entity_type.manager');
    $workspace = $types->getStorage('bb_workspace')->create([
      'name' => 'Team world 3',
      'slug' => 'team-world-3',
      'owner_user_id' => $w['O']->id(),
    ]);
    $workspace->save();
    $team = $types->getStorage('bb_team')->create([
      'name' => 'Team 3',
      'workspace_id' => $workspace->id(),
      'owner_user_id' => $w['O']->id(),
    ]);
    $team->save();
    $this->addMembership($workspace, $w['L'], ['contributor']);
    $this->addMembership($workspace, $w['M'], ['contributor']);
    $this->addMembership($team, $w['L'], ['lead']);
    $this->addMembership($team, $w['M']);
    $this->container->get('bb_track.worklog_scope')->reset();

    $range = ['from' => '2026-12-08', 'to' => '2026-12-08'];
    $outputs = $this->outputs($this->statusAs('L', ['team' => $team->uuid()] + $range));

    self::assertSame([$w['L']->uuid(), $w['M']->uuid(), $w['O']->uuid()], array_column($outputs['members'], 'uuid'));
    foreach ($outputs['members'] as $member) {
      self::assertSame(0, $member['open_submissions']);
      self::assertNull($member['last_recorded_date']);
      self::assertSame(0, $member['days'][0]['recorded_seconds']);
      self::assertSame(0, $member['days'][0]['proposed_seconds']);
    }
  }

}
