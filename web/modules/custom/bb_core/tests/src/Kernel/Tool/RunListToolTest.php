<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A ticket's runs through their tool: newest first, paged, read-scoped.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class RunListToolTest extends BakersToolTestBase {

  use ForeignWorkspaceTrait;

  private const WINDOW = ['from' => '2026-10-01T00:00:00Z', 'to' => '2026-10-02T00:00:00.000Z'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    Role::load('skill_user')->grantPermissions(['view bb_run'])->save();
  }

  /**
   * The tool takes a ticket, machine or conductor, restartable and paging.
   */
  public function testInputAllowlist(): void {
    $tool = $this->container->get('plugin.manager.tool')->createInstance('bakers_run_list');
    self::assertSame(['ticket', 'machine_id', 'conductor', 'restartable', 'from', 'to', 'limit', 'offset'], array_keys($tool->getInputDefinitions()));
  }

  /**
   * Runs of the ticket only, newest first, without logs; paged.
   */
  public function testListsTheTicketsRunsNewestFirst(): void {
    $ticket = $this->ticket('RL-1');
    $first = $this->seedRun($ticket, [
      'state' => 'done',
      'closed' => TRUE,
      'started_at' => 1700000000,
      'agent' => 'claude',
      'state_at_start' => 'implementation',
    ]);
    $second = $this->seedRun($ticket, ['state' => 'failed']);
    $third = $this->seedRun($ticket, ['state' => 'running']);
    $this->seedRun($this->ticket('RL-2'), ['state' => 'running']);

    $out = $this->outputs($this->runTool('bakers_run_list', ['ticket' => $ticket->getIdentifier(), 'limit' => 2]));
    self::assertSame([$third->uuid(), $second->uuid()], array_column($out['runs'], 'uuid'));
    self::assertSame(2, $out['next_offset']);

    $out = $this->outputs($this->runTool('bakers_run_list', ['ticket' => $ticket->uuid(), 'offset' => 2]));
    self::assertNull($out['next_offset']);
    self::assertSame([
      [
        'uuid' => $first->uuid(),
        'state' => 'done',
        'state_at_start' => 'implementation',
        'agent' => 'claude',
        'conductor' => $first->get('conductor_id')->entity->uuid(),
        'started_at' => 1700000000,
        'closed' => TRUE,
        'number' => (int) $first->id(),
        'ticket' => $ticket->getIdentifier(),
        'ticket_title' => $ticket->getTitle(),
        'closed_date' => NULL,
        'ticket_uuid' => $ticket->uuid(),
        'project' => $this->project->uuid(),
        'project_name' => 'tool-project',
      ],
    ], $out['runs']);
    self::assertFalse($out['omitted']);
  }

  /**
   * A window lists the caller's runs overlapping it, in large pages.
   *
   * Overlapping, never-closed and unstarted runs are in; runs closed before
   * the window, started after it or owned by others are out.
   */
  public function testWindowListsOwnOverlappingRuns(): void {
    $ticket = $this->ticket('RL-5');
    $peer = $this->account('peer', ['skill_user']);
    $this->addMembership($this->workspace, $peer, ['contributor']);
    $overlap = $this->windowRun($ticket, '2026-09-30T22:00:00Z', '2026-10-01T02:00:00Z');
    $old_open = $this->windowRun($ticket, '2026-09-01T08:00:00Z', NULL);
    $unstarted = $this->windowRun($ticket, NULL, NULL, ['created' => strtotime('2026-10-01T05:00:00Z')]);
    $this->windowRun($ticket, '2026-09-29T08:00:00Z', '2026-09-30T08:00:00Z');
    $this->windowRun($ticket, '2026-10-02T01:00:00Z', NULL);
    $this->windowRun($ticket, '2026-10-01T08:00:00Z', '2026-10-01T09:00:00Z', ['owner_user_id' => $peer->id()]);

    $first = $this->outputs($this->runTool('bakers_run_list', self::WINDOW + ['limit' => 2]));
    self::assertSame([$overlap->uuid(), $old_open->uuid()], array_column($first['runs'], 'uuid'));
    self::assertSame(2, $first['next_offset']);
    self::assertFalse($first['omitted']);
    self::assertSame([
      'uuid' => $overlap->uuid(),
      'state' => 'done',
      'state_at_start' => 'working',
      'agent' => 'claude',
      'conductor' => $overlap->get('conductor_id')->entity->uuid(),
      'started_at' => strtotime('2026-09-30T22:00:00Z'),
      'closed' => TRUE,
      'number' => (int) $overlap->id(),
      'ticket' => $ticket->getIdentifier(),
      'ticket_title' => $ticket->getTitle(),
      'closed_date' => strtotime('2026-10-01T02:00:00Z'),
      'ticket_uuid' => $ticket->uuid(),
      'project' => $this->project->uuid(),
      'project_name' => 'tool-project',
    ], $first['runs'][0]);
    self::assertNull($first['runs'][1]['closed_date']);

    $second = $this->outputs($this->runTool('bakers_run_list', self::WINDOW + ['limit' => 1000, 'offset' => 2]));
    self::assertSame([$unstarted->uuid()], array_column($second['runs'], 'uuid'));
    self::assertNull($second['runs'][0]['started_at']);
    self::assertNull($second['next_offset']);
  }

  /**
   * The caller's own thread runs are not in the window.
   */
  public function testWindowLeavesThreadRunsOut(): void {
    $run = $this->windowRun($this->ticket('RL-8'), '2026-10-01T08:00:00Z', NULL);
    $etm = $this->container->get('entity_type.manager');
    $thread = $etm->getStorage('bb_thread')->create([
      'title' => 'Ask',
      'project_id' => $this->project->id(),
      'conductor_id' => $run->get('conductor_id')->target_id,
    ]);
    $thread->save();
    $etm->getStorage('bb_run')->create([
      'type' => 'thread',
      'thread_id' => $thread->id(),
      'owner_user_id' => $this->actor->id(),
      'state' => 'running',
      'started_at' => strtotime('2026-10-01T08:00:00Z'),
    ])->save();

    $out = $this->outputs($this->runTool('bakers_run_list', self::WINDOW));
    self::assertSame([$run->uuid()], array_column($out['runs'], 'uuid'));
    self::assertFalse($out['omitted']);
  }

  /**
   * A run whose ticket the caller cannot read lists without it, as omitted.
   */
  public function testWindowOmitsUnreadableTicket(): void {
    $ticket = $this->ticket('RL-6');
    $this->container->get('entity_type.manager')->getStorage('user_role')
      ->create(['id' => 'run_reader', 'label' => 'Run reader'])->save();
    Role::load('run_reader')->grantPermissions(['view bb_run'])->save();
    $blind = $this->account('blind', ['run_reader']);
    $this->addMembership($this->workspace, $blind, ['contributor']);
    $run = $this->windowRun($ticket, '2026-10-01T08:00:00Z', '2026-10-01T09:00:00Z', ['owner_user_id' => $blind->id()]);
    $this->container->get('current_user')->setAccount($blind);
    self::assertFalse($ticket->access('view', $blind));
    $out = $this->outputs($this->runTool('bakers_run_list', self::WINDOW));
    self::assertSame([$run->uuid()], array_column($out['runs'], 'uuid'));
    self::assertNull($out['runs'][0]['ticket_uuid']);
    self::assertSame('', $out['runs'][0]['ticket']);
    self::assertNull($out['runs'][0]['project']);
    self::assertTrue($out['omitted']);
  }

  /**
   * Invalid windows and pages are refused, never answered as empty.
   */
  public function testWindowRefusesInvalidSelections(): void {
    foreach ([
      ['from' => '2026-10-01', 'to' => '2026-10-02T00:00:00Z'],
      ['from' => '2026-02-30T00:00:00Z', 'to' => '2026-03-02T00:00:00Z'],
      ['from' => '2026-10-02T00:00:00Z', 'to' => '2026-10-01T00:00:00Z'],
      ['from' => '2025-01-01T00:00:00Z', 'to' => '2026-02-06T00:00:00Z'],
      ['from' => '2026-10-01T00:00:00Z'],
      self::WINDOW + ['ticket' => 'RL-1'],
      self::WINDOW + ['limit' => 1001],
      self::WINDOW + ['limit' => 0],
    ] as $selection) {
      self::assertFalse($this->runTool('bakers_run_list', $selection)->isSuccess(), var_export($selection, TRUE));
    }
    // The large page is the window's alone.
    $this->ticket('RL-7');
    self::assertFalse($this->runTool('bakers_run_list', ['ticket' => 'RL-7', 'limit' => 101])->isSuccess());
  }

  /**
   * Creates a run of the actor in the window fixtures.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param string|null $started
   *   Start instant, or NULL for an unstarted run.
   * @param string|null $closed
   *   Close instant, or NULL for an open run.
   * @param array<string, mixed> $values
   *   Further run field values.
   */
  private function windowRun(BbTicketInterface $ticket, ?string $started, ?string $closed, array $values = []): BbRunInterface {
    return $this->seedRun($ticket, $values + [
      'owner_user_id' => $this->actor->id(),
      'state' => $closed ? 'done' : 'running',
      'state_at_start' => 'working',
      'agent' => 'claude',
      'closed' => $closed !== NULL,
      'started_at' => $started ? strtotime($started) : NULL,
      'closed_date' => $closed ? strtotime($closed) : NULL,
      'created' => strtotime('2026-09-01T00:00:00Z'),
    ]);
  }

  /**
   * An outsider cannot read the ticket, so sees none of its runs.
   */
  public function testOutsiderIsRefused(): void {
    $ticket = $this->ticket('RL-3');
    $this->seedRun($ticket, ['state' => 'running']);
    $this->container->get('current_user')->setAccount($this->account('outsider', ['skill_user']));
    $this->assertFailure($this->runTool('bakers_run_list', ['ticket' => $ticket->getIdentifier()]), 'does not exist or is not readable');
  }

  /**
   * Another workspace's contributor sees none of this ticket's runs.
   */
  public function testForeignContributorIsRefused(): void {
    $ticket = $this->ticket('RL-4');
    $this->seedRun($ticket, ['state' => 'running']);
    $this->foreignWorkspace();
    $this->assertFailure($this->runTool('bakers_run_list', ['ticket' => $ticket->getIdentifier()]), 'does not exist or is not readable');
  }

  /**
   * Creates a run of the ticket on a fresh conductor of the project.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param array<string, mixed> $values
   *   Run field values.
   */
  private function seedRun(BbTicketInterface $ticket, array $values): BbRunInterface {
    $etm = $this->container->get('entity_type.manager');
    $name = 'node-' . $this->randomMachineName();
    $conductor = $etm->getStorage('bb_conductor')->create([
      'conductor_id' => $name,
      'label' => $name,
      'owner_user_id' => $this->actor->id(),
      'status' => 'online',
      'project_id' => $this->project->id(),
    ]);
    $conductor->save();
    $values += ['ticket_id' => $ticket->id(), 'conductor_id' => $conductor->id()];
    $run = $etm->getStorage('bb_run')->create($values);
    assert($run instanceof BbRunInterface);
    $run->save();
    return $run;
  }

}
