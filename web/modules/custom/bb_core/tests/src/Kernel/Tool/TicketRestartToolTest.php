<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers bakers_ticket_restart: each ticket's current runs end, all or none.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TicketRestartToolTest extends BakersToolTestBase {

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
   * The runs a ticket has at the call end, also one claimed after a listing.
   */
  public function testRestartsTheCurrentRunsAndSkipsTheRest(): void {
    $conductor = $this->conductor('node-1', $this->account('machine-owner'));
    $ticket = $this->ticket('RST-1');
    $listed = $this->runOn($ticket, $conductor, 'failed');
    $claimed = $this->runOn($ticket, $conductor, 'claimed');
    $frozen = $this->ticket('RST-2');
    $frozen->setFrozen(TRUE);
    $frozen->save();
    $frozen_run = $this->runOn($frozen, $conductor, 'running');
    $idle = $this->ticket('RST-3');
    $closed = $this->ticket('RST-7', ['closed' => TRUE]);
    $closed_run = $this->runOn($closed, $conductor, 'running');
    [$one, $two, $three, $four] = [
      $ticket->getIdentifier(),
      $frozen->getIdentifier(),
      $idle->getIdentifier(),
      $closed->getIdentifier(),
    ];

    $outputs = $this->outputs($this->runTool('bakers_ticket_restart', [
      'tickets' => [$one, $two, $three, $four],
      'reason' => 'Restart runs (machine box-1)',
    ]));

    self::assertSame([$one], $outputs['restarted']);
    self::assertSame([['run' => $claimed->uuid(), 'ticket' => $one]], $outputs['cancelled']);
    self::assertSame([$two, $three, $four], $outputs['skipped']);
    self::assertSame('cancelled', $this->reloadRun($claimed)->getRunState());
    self::assertStringContainsString('cancelled by actor: Restart runs (machine box-1)', (string) $this->reloadRun($claimed)->getErrorLog());
    self::assertSame('failed', $this->reloadRun($listed)->getRunState(), 'A superseded failed run is history.');
    self::assertSame('running', $this->reloadRun($frozen_run)->getRunState());
    self::assertSame('running', $this->reloadRun($closed_run)->getRunState());
  }

  /**
   * One ticket whose run the caller may not end refuses the whole call.
   */
  public function testOneRefusedTicketRestartsNothing(): void {
    $etm = $this->container->get('entity_type.manager');
    $etm->getStorage('user_role')->create(['id' => 'own_editor', 'label' => 'Own editor'])->save();
    Role::load('own_editor')->grantPermissions(['view bb_ticket', 'update own bb_ticket', 'view bb_project'])->save();
    $owner = $this->account('box-owner', ['own_editor']);
    foreach ($etm->getStorage('bb_team')->loadByProperties(['name' => 'tool-team']) as $team) {
      $this->addMembership($team, $owner);
    }
    $machine = $etm->getStorage('bb_machine')->create([
      'name' => 'box-1',
      'host_key' => 'box-1',
      'owner_user_id' => $owner->id(),
    ]);
    assert($machine instanceof ContentEntityInterface);
    $machine->save();
    $here = $this->conductor('box-1-here', $owner, $machine);
    $mine = $this->ticket('RST-4', ['owner_user_id' => $this->actor->id()]);
    $foreign = $this->ticket('RST-5', ['owner_user_id' => $this->actor->id()]);
    $theirs = $this->runOn($mine, $here, 'running');
    $elsewhere = $this->runOn($foreign, $this->conductor('node-2', $this->actor), 'running');
    $this->container->get('current_user')->setAccount($owner);

    $both = ['tickets' => [$mine->getIdentifier(), $foreign->getIdentifier()], 'reason' => 'stop'];
    $this->assertFailure($this->runTool('bakers_ticket_restart', $both), 'may not cancel run ' . $elsewhere->uuid());
    self::assertSame('running', $this->reloadRun($theirs)->getRunState());
    self::assertSame('running', $this->reloadRun($elsewhere)->getRunState());

    $this->outputs($this->runTool('bakers_ticket_restart', ['tickets' => [$mine->getIdentifier()], 'reason' => 'stop']));
    self::assertSame('cancelled', $this->reloadRun($theirs)->getRunState());
  }

  /**
   * An unreadable ticket and an empty list are refused.
   */
  public function testUnknownTicketOrNoneIsRefused(): void {
    $ticket = $this->ticket('RST-6');
    $run = $this->runOn($ticket, $this->conductor('node-3', $this->account('machine-owner')), 'running');
    $unknown = ['tickets' => [$ticket->getIdentifier(), 'NOPE-1'], 'reason' => 'stop'];
    $this->assertFailure($this->runTool('bakers_ticket_restart', $unknown), 'NOPE-1');
    $this->assertFailure($this->runTool('bakers_ticket_restart', ['tickets' => [], 'reason' => 'stop']), 'Give at least one ticket');
    self::assertSame('running', $this->reloadRun($run)->getRunState());
  }

  /**
   * Creates a conductor of the owner, on a machine when given.
   */
  private function conductor(string $id, UserInterface $owner, ?ContentEntityInterface $machine = NULL): ContentEntityInterface {
    $conductor = $this->container->get('entity_type.manager')->getStorage('bb_conductor')->create([
      'conductor_id' => $id,
      'label' => $id,
      'owner_user_id' => $owner->id(),
      'status' => 'online',
      'project_id' => $this->project->id(),
      'machine' => $machine?->id(),
    ]);
    assert($conductor instanceof ContentEntityInterface);
    $conductor->save();
    return $conductor;
  }

  /**
   * Creates a run of the ticket on the conductor, owned as a claim writes it.
   */
  private function runOn(BbTicketInterface $ticket, ContentEntityInterface $conductor, string $state): BbRunInterface {
    $run = $this->container->get('entity_type.manager')->getStorage('bb_run')->create([
      'ticket_id' => $ticket->id(),
      'conductor_id' => $conductor->id(),
      'owner_user_id' => $conductor->get('owner_user_id')->target_id,
      'state' => $state,
    ]);
    assert($run instanceof BbRunInterface);
    $run->save();
    return $run;
  }

  /**
   * The stored run.
   */
  private function reloadRun(BbRunInterface $run): BbRunInterface {
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_run')->loadUnchanged($run->id());
    assert($stored instanceof BbRunInterface);
    return $stored;
  }

}
