<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel\Tool;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Time evidence reads the caller's runs of a window in large compact pages.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class RunListToolTest extends TimeToolTestBase {

  private const WINDOW = ['from' => '2026-10-01T00:00:00Z', 'to' => '2026-10-02T00:00:00.000Z'];

  /**
   * The ticket the runs work on.
   */
  private ContentEntityInterface $ticket;

  /**
   * A conductor-running account; the window's reader.
   */
  private UserInterface $runner;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['bb_conductor', 'bb_comment', 'bb_run', 'bb_term'] as $type) {
      $this->installEntitySchema($type);
    }
    $ticket = $this->container->get('entity_type.manager')->getStorage('bb_ticket')->create([
      'title' => 'Evidence',
      'project_id' => $this->project->id(),
      'workflow' => 'bb_work',
    ]);
    $ticket->save();
    assert($ticket instanceof ContentEntityInterface);
    $this->ticket = $ticket;
    $this->runner = $this->member(['view bb_ticket', 'view bb_project', 'view bb_group']);
  }

  /**
   * Overlapping, never-closed and unstarted runs page in; others stay out.
   */
  public function testWindowPagesOwnRuns(): void {
    $overlap = $this->saveRun('2026-09-30T22:00:00Z', '2026-10-01T02:00:00Z');
    $old_open = $this->saveRun('2026-09-01T08:00:00Z', NULL);
    $unstarted = $this->saveRun(NULL, NULL, ['created' => strtotime('2026-10-01T05:00:00Z')]);
    $this->saveRun('2026-09-29T08:00:00Z', '2026-09-30T08:00:00Z');
    $this->saveRun('2026-10-02T01:00:00Z', NULL);
    $this->saveRun('2026-10-01T08:00:00Z', '2026-10-01T09:00:00Z', ['owner_user_id' => $this->peer->id()]);
    $this->container->get('current_user')->setAccount($this->runner);

    $first = $this->outputs($this->runTool('bakers_track_run_list', self::WINDOW + ['limit' => 2]));
    self::assertSame([$overlap->uuid(), $old_open->uuid()], array_column($first['data'], 'id'));
    self::assertSame([
      'id' => $overlap->uuid(),
      'started_at' => strtotime('2026-09-30T22:00:00Z'),
      'closed_date' => strtotime('2026-10-01T02:00:00Z'),
      'state' => 'done',
      'state_at_start' => 'working',
      'ticket_id' => $this->ticket->uuid(),
      'conductor_id' => NULL,
    ], $first['data'][0]);
    self::assertNull($first['data'][1]['closed_date']);
    $ticket_row = [
      'id' => $this->ticket->uuid(),
      'identifier' => $this->ticket->get('identifier')->value,
      'title' => 'Evidence',
      'project_id' => $this->project->uuid(),
    ];
    self::assertSame([$ticket_row], $first['tickets']);
    self::assertSame([['id' => $this->project->uuid(), 'name' => 'Work']], $first['projects']);
    self::assertFalse($first['omitted']);
    self::assertSame(2, $first['next_offset']);

    $second = $this->outputs($this->runTool('bakers_track_run_list', self::WINDOW + ['limit' => 2, 'offset' => 2]));
    self::assertSame([$unstarted->uuid()], array_column($second['data'], 'id'));
    self::assertNull($second['data'][0]['started_at']);
    self::assertNull($second['next_offset'] ?? NULL);
  }

  /**
   * A ticket the caller cannot read is null and sets omitted.
   */
  public function testUnreadableTicketIsOmitted(): void {
    $this->runner = $this->member([]);
    $run = $this->saveRun('2026-10-01T08:00:00Z', '2026-10-01T09:00:00Z');
    $this->container->get('current_user')->setAccount($this->runner);
    self::assertFalse($this->ticket->access('view', $this->runner));
    $data = $this->outputs($this->runTool('bakers_track_run_list', self::WINDOW));
    self::assertSame([$run->uuid()], array_column($data['data'], 'id'));
    self::assertNull($data['data'][0]['ticket_id']);
    self::assertSame([], $data['tickets']);
    self::assertTrue($data['omitted']);
  }

  /**
   * Invalid windows, pages and anonymous reads are refused, never empty.
   */
  public function testInvalidAndAnonymousReads(): void {
    $this->container->get('current_user')->setAccount($this->runner);
    foreach ([
      ['from' => '2026-10-01', 'to' => '2026-10-02T00:00:00Z'],
      ['from' => '2026-02-30T00:00:00Z', 'to' => '2026-03-02T00:00:00Z'],
      ['from' => '2026-10-02T00:00:00Z', 'to' => '2026-10-01T00:00:00Z'],
      ['from' => '2025-01-01T00:00:00Z', 'to' => '2026-02-06T00:00:00Z'],
      self::WINDOW + ['limit' => 0],
      self::WINDOW + ['limit' => 1001],
      self::WINDOW + ['offset' => -1],
      self::WINDOW + ['owner' => $this->peer->uuid()],
    ] as $selection) {
      self::assertFalse($this->runTool('bakers_track_run_list', $selection)->isSuccess(), var_export($selection, TRUE));
    }
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    self::assertFalse($this->runTool('bakers_track_run_list', self::WINDOW)->isSuccess());
  }

  /**
   * A workspace contributor who runs conductors.
   *
   * @param array<string> $permissions
   *   Further permissions.
   */
  private function member(array $permissions): UserInterface {
    $user = $this->createUser(['register bakers conductor', ...$permissions]);
    assert($user instanceof UserInterface);
    $this->addMembership($this->fixtureWorkspace(), $user, ['contributor']);
    return $user;
  }

  /**
   * Saves a run of the runner on the fixture ticket.
   *
   * @param string|null $started
   *   Start instant, or NULL for an unstarted run.
   * @param string|null $closed
   *   Close instant, or NULL for an open run.
   * @param array<string, mixed> $values
   *   Further values.
   */
  private function saveRun(?string $started, ?string $closed, array $values = []): ContentEntityInterface {
    $run = $this->container->get('entity_type.manager')->getStorage('bb_run')->create($values + [
      'ticket_id' => $this->ticket->id(),
      'owner_user_id' => $this->runner->id(),
      'state' => $closed ? 'done' : 'running',
      'state_at_start' => 'working',
      'started_at' => $started ? strtotime($started) : NULL,
      'closed_date' => $closed ? strtotime($closed) : NULL,
      'created' => strtotime('2026-09-01T00:00:00Z'),
    ]);
    $run->save();
    assert($run instanceof ContentEntityInterface);
    return $run;
  }

}
