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
 * Covers what bakers_run_cancel takes, returns and refuses.
 *
 * RunInterventionsTest covers which runs end and who may end them.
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
   * With machine_id, each cancelled run is listed with its ticket.
   */
  public function testCancelsByMachine(): void {
    $here = $this->conductor('box-1-here', $this->actor, $this->machine($this->actor, 'box-1'));
    $first = $this->ticket('MAC-1');
    $second = $this->ticket('MAC-2');
    $runs = [$this->runOn($first, $here, 'running'), $this->runOn($second, $here, 'claimed')];

    $result = $this->runTool('bakers_run_cancel', ['machine_id' => 'box-1', 'reason' => 'box restarted']);

    $outputs = $this->outputs($result);
    self::assertSame('Runs cancelled.', (string) $result->getMessage());
    self::assertEqualsCanonicalizing([
      ['run' => $runs[0]->uuid(), 'ticket' => $first->getIdentifier()],
      ['run' => $runs[1]->uuid(), 'ticket' => $second->getIdentifier()],
    ], $outputs['cancelled']);
    self::assertSame(array_column($outputs['cancelled'], 'run'), $outputs['runs']);
    foreach ($runs as $run) {
      self::assertSame('cancelled', $this->reloadRun($run)->getRunState());
    }
  }

  /**
   * An unknown machine is no error: the call succeeds with empty lists.
   */
  public function testUnknownMachineCancelsNothing(): void {
    $result = $this->runTool('bakers_run_cancel', ['machine_id' => 'no-such-box', 'reason' => 'stop']);
    $outputs = $this->outputs($result);
    self::assertSame([], $outputs['runs']);
    self::assertSame([], $outputs['cancelled']);
    self::assertSame('No active run cancelled.', (string) $result->getMessage());
  }

  /**
   * With runs, the named run ends once; the others go on.
   */
  public function testCancelsNamedRuns(): void {
    $named = $this->seedRun($this->ticket('SEL-1'), 'running', $this->actor);
    $kept = $this->seedRun($this->ticket('SEL-2'), 'claimed', $this->account('run-owner'));

    $outputs = $this->outputs($this->runTool('bakers_run_cancel', [
      'runs' => [$named->uuid(), $named->uuid()],
      'reason' => 'stop',
    ]));

    self::assertSame([$named->uuid()], $outputs['runs']);
    self::assertSame('cancelled', $this->reloadRun($named)->getRunState());
    self::assertSame('claimed', $this->reloadRun($kept)->getRunState());
  }

  /**
   * An unknown run is refused like a forbidden one; no run changes.
   */
  public function testUnknownRunIsRefused(): void {
    $run = $this->seedRun($this->ticket('SEL-5'), 'running', $this->actor);
    $this->assertFailure($this->runTool('bakers_run_cancel', [
      'runs' => [$run->uuid(), 'no-such-run'],
      'reason' => 'stop',
    ]), 'You may not cancel run no-such-run.');
    self::assertSame('running', $this->reloadRun($run)->getRunState());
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
   * Creates a conductor of the owner on the machine.
   */
  private function conductor(string $id, UserInterface $owner, ContentEntityInterface $machine): BbConductorInterface {
    $conductor = $this->container->get('entity_type.manager')->getStorage('bb_conductor')->create([
      'conductor_id' => $id,
      'label' => $id,
      'owner_user_id' => $owner->id(),
      'status' => 'online',
      'project_id' => $this->project->id(),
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
   * The run as stored.
   */
  private function reloadRun(BbRunInterface $run): BbRunInterface {
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_run')->loadUnchanged($run->id());
    assert($stored instanceof BbRunInterface);
    return $stored;
  }

}
