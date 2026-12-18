<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers bakers_run_cancel: a ticket's active runs end as `cancelled`.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class RunCancelToolTest extends BakersToolTestBase {

  /**
   * {@inheritdoc}
   *
   * The run's error log is written to the private stream.
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('stream_wrapper.private', 'Drupal\Core\StreamWrapper\PrivateStream')
      ->addTag('stream_wrapper', ['scheme' => 'private']);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    $this->installEntitySchema('bb_machine');
  }

  /**
   * A ticket editor cancels the active run; the reason lands in its log.
   */
  public function testEditorCancelsActiveRun(): void {
    $ticket = $this->ticket('RUN-1');
    $run = $this->seedRun($ticket, 'running', $this->account('machine-owner'));

    $outputs = $this->outputs($this->runTool('bakers_run_cancel', [
      'ticket' => $ticket->getIdentifier(),
      'reason' => 'wrong branch',
    ]));

    self::assertSame([$run->uuid()], $outputs['runs']);
    self::assertSame([['run' => $run->uuid(), 'ticket' => $ticket->getIdentifier()]], $outputs['cancelled']);
    self::assertSame([], $this->comments($ticket), 'A cancel by ticket posts no comment.');
    $stored = $this->reloadRun($run);
    self::assertSame('cancelled', $stored->getRunState());
    self::assertStringContainsString('cancelled by actor: wrong branch', (string) $stored->getErrorLog());
  }

  /**
   * A reader who may not edit the ticket is refused; the run keeps running.
   */
  public function testReaderIsRefused(): void {
    $ticket = $this->ticket('RUN-2');
    $run = $this->seedRun($ticket, 'running', $this->account('machine-owner'));
    $etm = $this->container->get('entity_type.manager');
    $etm->getStorage('user_role')->create(['id' => 'viewer', 'label' => 'Viewer'])->save();
    Role::load('viewer')->grantPermissions(['view bb_ticket', 'view bb_project'])->save();
    $reader = $this->account('reader', ['viewer']);
    foreach ($etm->getStorage('bb_team')->loadByProperties(['name' => 'tool-team']) as $team) {
      $this->addMembership($team, $reader);
    }
    $this->container->get('current_user')->setAccount($reader);

    $this->assertFailure($this->runTool('bakers_run_cancel', ['ticket' => $ticket->getIdentifier(), 'reason' => 'stop']), 'may not cancel run ' . $run->uuid());
    self::assertSame('running', $this->reloadRun($run)->getRunState());
  }

  /**
   * A ticket with only terminal runs has nothing to cancel.
   */
  public function testTicketWithoutActiveRunIsRefused(): void {
    $ticket = $this->ticket('RUN-3');
    $run = $this->seedRun($ticket, 'done', $this->account('machine-owner'));

    $this->assertFailure($this->runTool('bakers_run_cancel', ['ticket' => $ticket->getIdentifier(), 'reason' => 'stop']), 'has no active run');
    self::assertSame('done', $this->reloadRun($run)->getRunState());
  }

  /**
   * On a parked ticket the newest failed run is cancelled; every run stays.
   */
  public function testParkedTicketCancelsNewestFailedRun(): void {
    $ticket = $this->ticket('RUN-6');
    $runs = $this->seedFailedRuns($ticket, 3);
    $newest = $runs[2];

    $outputs = $this->outputs($this->runTool('bakers_run_cancel', [
      'ticket' => $ticket->getIdentifier(),
      'reason' => 'ddev fixed',
    ]));

    self::assertSame([$newest->uuid()], $outputs['runs']);
    foreach ($runs as $run) {
      $stored = $this->reloadRun($run);
      self::assertSame($run->id() === $newest->id() ? 'cancelled' : 'failed', $stored->getRunState());
      self::assertStringContainsString('ddev start failed', (string) $stored->getErrorLog());
    }
    self::assertStringContainsString('cancelled by actor: ddev fixed', (string) $this->reloadRun($newest)->getErrorLog());
    self::assertFalse($this->container->get('bb_core.failed_run_circuit_breaker')->isTripped($ticket));
  }

  /**
   * A ticket waiting after one failed run is restarted at once.
   */
  public function testWaitingTicketCancelsNewestFailedRun(): void {
    $ticket = $this->ticket('RUN-9');
    [$run] = $this->seedFailedRuns($ticket, 1);
    $breaker = $this->container->get('bb_core.failed_run_circuit_breaker');
    self::assertTrue($breaker->isTripped($ticket));

    $outputs = $this->outputs($this->runTool('bakers_run_cancel', [
      'ticket' => $ticket->getIdentifier(),
      'reason' => 'ddev fixed',
    ]));

    self::assertSame([$run->uuid()], $outputs['runs']);
    self::assertSame('cancelled', $this->reloadRun($run)->getRunState());
    self::assertFalse($breaker->isTripped($ticket));
  }

  /**
   * Failed runs past their wait do not park the ticket: none is cancelled.
   */
  public function testUnparkedFailedRunsAreRefused(): void {
    $ticket = $this->ticket('RUN-7');
    $runs = $this->seedFailedRuns($ticket, 2);
    $this->container->get('database')->update('bb_run')
      ->fields(['changed' => $this->container->get('datetime.time')->getRequestTime() - 3600])
      ->condition('ticket_id', $ticket->id())
      ->execute();
    $this->container->get('entity_type.manager')->getStorage('bb_run')->resetCache();

    $this->assertFailure($this->runTool('bakers_run_cancel', ['ticket' => $ticket->getIdentifier(), 'reason' => 'stop']), 'has no active run');
    foreach ($runs as $run) {
      self::assertSame('failed', $this->reloadRun($run)->getRunState());
    }
  }

  /**
   * A reader who may not edit the ticket cannot restart a parked ticket.
   */
  public function testReaderMayNotRestartParkedTicket(): void {
    $ticket = $this->ticket('RUN-8');
    $runs = $this->seedFailedRuns($ticket, 3);
    $etm = $this->container->get('entity_type.manager');
    $etm->getStorage('user_role')->create(['id' => 'viewer', 'label' => 'Viewer'])->save();
    Role::load('viewer')->grantPermissions(['view bb_ticket', 'view bb_project'])->save();
    $reader = $this->account('reader', ['viewer']);
    foreach ($etm->getStorage('bb_team')->loadByProperties(['name' => 'tool-team']) as $team) {
      $this->addMembership($team, $reader);
    }
    $this->container->get('current_user')->setAccount($reader);

    $this->assertFailure($this->runTool('bakers_run_cancel', ['ticket' => $ticket->getIdentifier(), 'reason' => 'stop']), 'may not cancel run');
    foreach ($runs as $run) {
      self::assertSame('failed', $this->reloadRun($run)->getRunState());
    }
  }

  /**
   * The agent, acting as its conductor's owner, cancels its own run.
   */
  public function testAgentCancelsItsOwnRun(): void {
    $ticket = $this->ticket('RUN-4');
    $run = $this->seedRun($ticket, 'claimed', $this->actor);

    $this->outputs($this->runTool('bakers_run_cancel', ['ticket' => $ticket->getIdentifier(), 'reason' => 'blocked']));

    self::assertSame('cancelled', $this->reloadRun($run)->getRunState());
  }

  /**
   * Two or none of ticket, machine_id and runs are refused; no run changes.
   */
  public function testTicketOrMachineOrRunsExactlyOne(): void {
    $ticket = $this->ticket('RUN-5');
    $run = $this->seedRun($ticket, 'running', $this->actor);

    foreach ([
      ['ticket' => $ticket->getIdentifier(), 'machine_id' => 'box-1', 'reason' => 'stop'],
      ['ticket' => $ticket->getIdentifier(), 'runs' => [$run->uuid()], 'reason' => 'stop'],
      ['machine_id' => 'box-1', 'runs' => [$run->uuid()], 'reason' => 'stop'],
      ['runs' => [], 'reason' => 'stop'],
      ['reason' => 'stop'],
    ] as $values) {
      $this->assertFailure($this->runTool('bakers_run_cancel', $values), 'Give exactly one of ticket, machine_id or runs.');
    }
    self::assertSame('running', $this->reloadRun($run)->getRunState());
  }

  /**
   * The owner cancels every active run of one machine, across projects.
   */
  public function testOwnerCancelsByMachine(): void {
    [$box, $second_project] = [$this->machine($this->actor, 'box-1'), $this->secondProject()];
    $here = $this->conductor('box-1-here', $this->actor, $box);
    $there = $this->conductor('box-1-there', $this->actor, $box, $second_project);
    $label = $this->term('label', 'keep-me');
    $first = $this->ticket('MAC-1', ['labels' => [$label->id()], 'conductor_id' => $here->id()]);
    $second = $this->ticket('MAC-2', ['conductor_id' => $here->id()]);
    $third = $this->ticket('MAC-3', ['project_id' => $second_project->id(), 'conductor_id' => $there->id()]);
    $runs = [
      $this->runOn($first, $here, 'running'),
      $this->runOn($second, $here, 'claimed'),
      $this->runOn($third, $there, 'running'),
    ];
    $finished = $this->runOn($first, $here, 'done');
    $states = array_map(fn ($ticket) => $ticket->getState()->getId(), [$first, $second, $third]);

    $outputs = $this->outputs($this->runTool('bakers_run_cancel', ['machine_id' => 'box-1', 'reason' => 'box restarted']));

    $expected = [
      ['run' => $runs[0]->uuid(), 'ticket' => $first->getIdentifier()],
      ['run' => $runs[1]->uuid(), 'ticket' => $second->getIdentifier()],
      ['run' => $runs[2]->uuid(), 'ticket' => $third->getIdentifier()],
    ];
    self::assertEqualsCanonicalizing($expected, $outputs['cancelled']);
    self::assertEqualsCanonicalizing(array_column($expected, 'run'), $outputs['runs']);
    foreach ($runs as $run) {
      $stored = $this->reloadRun($run);
      self::assertSame('cancelled', $stored->getRunState());
      self::assertStringContainsString('cancelled by actor: box restarted', (string) $stored->getErrorLog());
    }
    self::assertSame('done', $this->reloadRun($finished)->getRunState());
    foreach ([$first, $second, $third] as $i => $ticket) {
      $comments = $this->comments($ticket);
      self::assertCount(1, $comments);
      self::assertSame('comment', $comments[0]->get('type')->value);
      self::assertSame((int) $this->actor->id(), (int) $comments[0]->get('author')->target_id);
      self::assertStringContainsString('Run ' . $runs[$i]->uuid() . ' cancelled by actor: box restarted', (string) $comments[0]->get('body')->value);
      $stored = $this->reload($ticket);
      self::assertSame($states[$i], $stored->getState()->getId());
      self::assertFalse($stored->isFrozen());
    }
    self::assertSame([(int) $label->id()], array_map('intval', array_column($this->reload($first)->get('labels')->getValue(), 'target_id')));

    $again = $this->runTool('bakers_run_cancel', ['machine_id' => 'box-1', 'reason' => 'box restarted']);
    self::assertSame([], $this->outputs($again)['runs'], 'A repeat call finds nothing to cancel.');
    self::assertSame('No active run cancelled.', (string) $again->getMessage());

    // A cancel is no failure: each ticket goes back to its own conductor.
    $claims = $this->container->get('bb_core.ticket_claim');
    foreach ([[$first, $here], [$second, $here], [$third, $there]] as [$ticket, $conductor]) {
      self::assertSame('claimed', $claims->claim($this->reload($ticket), $conductor)->getRunState());
    }
  }

  /**
   * A run on the machine whose ticket the owner may not edit is skipped.
   */
  public function testRunWithoutAccessIsSkipped(): void {
    // A conductor account that may edit only the tickets it owns.
    $etm = $this->container->get('entity_type.manager');
    $etm->getStorage('user_role')->create(['id' => 'own_editor', 'label' => 'Own editor'])->save();
    Role::load('own_editor')->grantPermissions([
      'view bb_ticket', 'update own bb_ticket', 'view bb_comment', 'create bb_comment',
      'use text format bb_rich', 'view bb_term', 'view bb_project', 'register bakers conductor',
    ])->save();
    $owner = $this->account('box-owner', ['own_editor']);
    foreach ($etm->getStorage('bb_team')->loadByProperties(['name' => 'tool-team']) as $team) {
      $this->addMembership($team, $owner);
    }
    $here = $this->conductor('box-1-here', $owner, $this->machine($owner, 'box-1'));
    $mine = $this->runOn($this->ticket('MAC-4', ['owner_user_id' => $owner->id()]), $here, 'running');
    $theirs = $this->runOn($this->ticket('MAC-5', ['owner_user_id' => $this->actor->id()]), $here, 'running');
    $this->container->get('current_user')->setAccount($owner);

    $outputs = $this->outputs($this->runTool('bakers_run_cancel', ['machine_id' => 'box-1', 'reason' => 'stop']));

    self::assertSame([$mine->uuid()], $outputs['runs']);
    self::assertSame('cancelled', $this->reloadRun($mine)->getRunState());
    self::assertSame('running', $this->reloadRun($theirs)->getRunState());
  }

  /**
   * A caller who may not comment cancels nothing by machine.
   */
  public function testCallerWithoutCommentAccessIsRefused(): void {
    $etm = $this->container->get('entity_type.manager');
    $etm->getStorage('user_role')->create(['id' => 'no_comment', 'label' => 'No comment'])->save();
    Role::load('no_comment')->grantPermissions([
      'view bb_ticket', 'update own bb_ticket', 'view bb_comment',
      'view bb_term', 'view bb_project', 'register bakers conductor',
    ])->save();
    $owner = $this->account('box-owner', ['no_comment']);
    foreach ($etm->getStorage('bb_team')->loadByProperties(['name' => 'tool-team']) as $team) {
      $this->addMembership($team, $owner);
    }
    $here = $this->conductor('box-1-here', $owner, $this->machine($owner, 'box-1'));
    $ticket = $this->ticket('MAC-7', ['owner_user_id' => $owner->id()]);
    $run = $this->runOn($ticket, $here, 'running');
    $this->container->get('current_user')->setAccount($owner);

    $this->assertFailure($this->runTool('bakers_run_cancel', ['machine_id' => 'box-1', 'reason' => 'stop']), 'You may not comment on tickets.');

    self::assertSame('running', $this->reloadRun($run)->getRunState());
    self::assertSame([], $this->comments($ticket));
  }

  /**
   * Another owner's machine looks exactly like an unknown one.
   */
  public function testForeignMachineRevealsNothing(): void {
    $box = $this->machine($this->actor, 'box-1');
    $run = $this->runOn($this->ticket('MAC-6'), $this->conductor('box-1-here', $this->actor, $box), 'running');
    $unknown = $this->runTool('bakers_run_cancel', ['machine_id' => 'no-such-box', 'reason' => 'stop']);

    $stranger = $this->account('stranger', ['skill_user']);
    foreach ($this->container->get('entity_type.manager')->getStorage('bb_team')->loadByProperties(['name' => 'tool-team']) as $team) {
      $this->addMembership($team, $stranger);
    }
    $this->container->get('current_user')->setAccount($stranger);
    $foreign = $this->runTool('bakers_run_cancel', ['machine_id' => 'box-1', 'reason' => 'stop']);

    self::assertSame($this->outputs($unknown), $this->outputs($foreign));
    self::assertSame((string) $unknown->getMessage(), (string) $foreign->getMessage());
    self::assertSame([], $this->outputs($foreign)['runs']);
    self::assertSame('running', $this->reloadRun($run)->getRunState());
  }

  /**
   * With runs, exactly those runs end: active, frozen or a newest failed one.
   */
  public function testRunsCancelsExactlyThoseRuns(): void {
    $owner = $this->account('run-owner');
    $first = $this->seedRun($this->ticket('SEL-1'), 'running', $owner);
    $kept = $this->seedRun($this->ticket('SEL-2'), 'claimed', $owner);
    $frozen = $this->ticket('SEL-3');
    $frozen->setFrozen(TRUE);
    $frozen->save();
    $frozen_run = $this->seedRun($frozen, 'running', $owner);
    $failed = $this->seedFailedRuns($this->ticket('SEL-4'), 1)[0];

    $outputs = $this->outputs($this->runTool('bakers_run_cancel', [
      'runs' => [$first->uuid(), $frozen_run->uuid(), $failed->uuid()],
      'reason' => 'Restart runs (ticket SEL-1)',
    ]));

    self::assertEqualsCanonicalizing([$first->uuid(), $frozen_run->uuid(), $failed->uuid()], $outputs['runs']);
    foreach ([$first, $frozen_run, $failed] as $run) {
      $stored = $this->reloadRun($run);
      self::assertSame('cancelled', $stored->getRunState());
      self::assertStringContainsString('cancelled by actor: Restart runs (ticket SEL-1)', (string) $stored->getErrorLog());
    }
    self::assertSame('claimed', $this->reloadRun($kept)->getRunState());
    self::assertSame([], $this->comments($frozen), 'A cancel by runs posts no comment.');
  }

  /**
   * One run that may not end refuses the whole call; no run changes.
   */
  public function testRunsAreAllOrNothing(): void {
    $owner = $this->account('run-owner');
    $active = $this->seedRun($this->ticket('SEL-5'), 'running', $owner);
    $done = $this->seedRun($this->ticket('SEL-6'), 'done', $owner);
    $older_failed = $this->seedFailedRuns($this->ticket('SEL-7'), 2)[0];

    foreach ([$done->uuid(), $older_failed->uuid(), 'no-such-run'] as $bad) {
      $this->assertFailure($this->runTool('bakers_run_cancel', ['runs' => [$active->uuid(), $bad], 'reason' => 'stop']), $bad);
    }
    self::assertSame('running', $this->reloadRun($active)->getRunState());
  }

  /**
   * A reader may not cancel by runs either.
   */
  public function testReaderIsRefusedByRuns(): void {
    $run = $this->seedRun($this->ticket('SEL-8'), 'running', $this->account('machine-owner'));
    $etm = $this->container->get('entity_type.manager');
    $etm->getStorage('user_role')->create(['id' => 'viewer', 'label' => 'Viewer'])->save();
    Role::load('viewer')->grantPermissions(['view bb_ticket', 'view bb_project'])->save();
    $reader = $this->account('reader', ['viewer']);
    foreach ($etm->getStorage('bb_team')->loadByProperties(['name' => 'tool-team']) as $team) {
      $this->addMembership($team, $reader);
    }
    $this->container->get('current_user')->setAccount($reader);

    $this->assertFailure($this->runTool('bakers_run_cancel', ['runs' => [$run->uuid()], 'reason' => 'stop']), 'may not cancel run ' . $run->uuid());
    self::assertSame('running', $this->reloadRun($run)->getRunState());
  }

  /**
   * The machine's owner restarts a run on it whose ticket they may not edit.
   */
  public function testMachineOwnerCancelsRunOfTicketTheyMayNotEdit(): void {
    $etm = $this->container->get('entity_type.manager');
    $etm->getStorage('user_role')->create(['id' => 'own_editor', 'label' => 'Own editor'])->save();
    Role::load('own_editor')->grantPermissions(['view bb_ticket', 'update own bb_ticket', 'view bb_project'])->save();
    $owner = $this->account('box-owner', ['own_editor']);
    foreach ($etm->getStorage('bb_team')->loadByProperties(['name' => 'tool-team']) as $team) {
      $this->addMembership($team, $owner);
    }
    $here = $this->conductor('box-1-here', $owner, $this->machine($owner, 'box-1'));
    $theirs = $this->runOn($this->ticket('SEL-9', ['owner_user_id' => $this->actor->id()]), $here, 'running');
    $elsewhere = $this->seedRun($this->ticket('SEL-10', ['owner_user_id' => $this->actor->id()]), 'running', $this->actor);
    $this->container->get('current_user')->setAccount($owner);

    $this->assertFailure($this->runTool('bakers_run_cancel', ['runs' => [$elsewhere->uuid()], 'reason' => 'stop']), 'may not cancel run');
    $outputs = $this->outputs($this->runTool('bakers_run_cancel', ['runs' => [$theirs->uuid()], 'reason' => 'stop']));

    self::assertSame([$theirs->uuid()], $outputs['runs']);
    self::assertSame('cancelled', $this->reloadRun($theirs)->getRunState());
    self::assertSame('running', $this->reloadRun($elsewhere)->getRunState());
  }

  /**
   * Creates a run of the ticket on a conductor owned by the given account.
   */
  private function seedRun(BbTicketInterface $ticket, string $state, UserInterface $owner): BbRunInterface {
    $etm = $this->container->get('entity_type.manager');
    $conductor = $etm->getStorage('bb_conductor')->create([
      'conductor_id' => 'node-' . $owner->id(),
      'label' => 'node-' . $owner->id(),
      'owner_user_id' => $owner->id(),
      'status' => 'online',
      'project_id' => $this->project->id(),
    ]);
    $conductor->save();
    $run = $etm->getStorage('bb_run')->create([
      'ticket_id' => $ticket->id(),
      'conductor_id' => $conductor->id(),
      'state' => $state,
    ]);
    assert($run instanceof BbRunInterface);
    $run->save();
    return $run;
  }

  /**
   * Creates failed runs of the ticket on one conductor, oldest first.
   *
   * @return list<\Drupal\bb_core\Entity\BbRunInterface>
   *   The runs.
   */
  private function seedFailedRuns(BbTicketInterface $ticket, int $count): array {
    $conductor = $this->container->get('entity_type.manager')->getStorage('bb_conductor')->create([
      'conductor_id' => 'failing-node',
      'label' => 'failing-node',
      'owner_user_id' => $this->account('machine-owner')->id(),
      'status' => 'online',
      'project_id' => $this->project->id(),
    ]);
    assert($conductor instanceof ContentEntityInterface);
    $conductor->save();
    $runs = [];
    for ($i = 0; $i < $count; $i++) {
      $run = $this->runOn($ticket, $conductor, 'failed');
      $run->setErrorLog('ddev start failed');
      $run->save();
      $runs[] = $run;
    }
    return $runs;
  }

  /**
   * Creates a machine of the owner with this machine_id.
   */
  private function machine(UserInterface $owner, string $host_key): ContentEntityInterface {
    $machine = $this->container->get('entity_type.manager')->getStorage('bb_machine')
      ->create(['name' => $host_key, 'host_key' => $host_key, 'owner_user_id' => $owner->id()]);
    assert($machine instanceof ContentEntityInterface);
    $machine->save();
    return $machine;
  }

  /**
   * Creates a conductor of the owner on the machine, for a project.
   */
  private function conductor(string $id, UserInterface $owner, ContentEntityInterface $machine, ?ContentEntityInterface $project = NULL): BbConductorInterface {
    $conductor = $this->container->get('entity_type.manager')->getStorage('bb_conductor')->create([
      'conductor_id' => $id,
      'label' => $id,
      'owner_user_id' => $owner->id(),
      'status' => 'online',
      'project_id' => ($project ?? $this->project)->id(),
      'machine' => $machine->id(),
    ]);
    assert($conductor instanceof BbConductorInterface);
    $conductor->save();
    return $conductor;
  }

  /**
   * Creates a run of the ticket on the conductor.
   */
  private function runOn(BbTicketInterface $ticket, ContentEntityInterface $conductor, string $state): BbRunInterface {
    $run = $this->container->get('entity_type.manager')->getStorage('bb_run')->create([
      'ticket_id' => $ticket->id(),
      'conductor_id' => $conductor->id(),
      // As a claim writes it: the run belongs to its conductor's owner.
      'owner_user_id' => $conductor->get('owner_user_id')->target_id,
      'state' => $state,
    ]);
    assert($run instanceof BbRunInterface);
    $run->save();
    return $run;
  }

  /**
   * A second project of the actor's group and team.
   */
  private function secondProject(): ContentEntityInterface {
    $project = $this->project->createDuplicate();
    $project->set('name', 'tool-project-2');
    $project->save();
    return $project;
  }

  /**
   * The ticket's comments, oldest first.
   *
   * @return list<\Drupal\Core\Entity\ContentEntityInterface>
   *   The comments.
   */
  private function comments(BbTicketInterface $ticket): array {
    /** @var list<\Drupal\Core\Entity\ContentEntityInterface> $comments */
    $comments = array_values($this->container->get('entity_type.manager')->getStorage('bb_comment')->loadByProperties(['ticket_id' => $ticket->id()]));
    return $comments;
  }

  /**
   * The run as stored.
   */
  private function reloadRun(BbRunInterface $run): BbRunInterface {
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_run')->loadUnchanged($run->id());
    assert($stored instanceof BbRunInterface);
    return $stored;
  }

}
