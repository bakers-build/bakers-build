<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\bb_core\Claim\RunClaimService;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\bb_core\Claim\ClaimConflictException;
use Drupal\bb_core\Claim\MachineCapacityException;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The limit `max_parallel` bounds the tickets a machine has, not their runs.
 *
 * A ticket takes a place with its first claim on the machine and keeps it
 * between its runs until it is closed or frozen. These tests drive the service
 * directly, with no client involved.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class MachineBudgetClaimTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og',
    'link', 'text', 'filter', 'bb_core',
  ];

  /**
   * {@inheritdoc}
   *
   * Core registers the `private` wrapper only when `file_private_path` is set
   * before the container is built, which is before setUp().
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('stream_wrapper.private', 'Drupal\Core\StreamWrapper\PrivateStream')
      ->addTag('stream_wrapper', ['scheme' => 'private']);
  }

  /**
   * The project every fixture belongs to.
   */
  private int $projectId;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_group', 'bb_workspace', 'bb_project',
      'bb_machine', 'bb_conductor', 'bb_ticket', 'bb_comment',
      'bb_thread', 'bb_run', 'bb_term', 'file',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    // Freeze, cancel and reassignment note their reason in the run's log file.
    $this->installSchema('file', ['file_usage']);
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    $this->installConfig(['user']);
    $this->createConductorUser('uid1-dummy');

    $etm = $this->container->get('entity_type.manager');
    $workspace = $etm->getStorage('bb_workspace')->create(['name' => 'test-workspace', 'slug' => 'test-workspace']);
    $workspace->save();
    $group = $etm->getStorage('bb_group')->create(['name' => 'test-group', 'workspace_id' => $workspace->id()]);
    $group->save();
    $project = $etm->getStorage('bb_project')->create(['name' => 'default-project', 'group_id' => $group->id()]);
    $project->save();
    $this->projectId = (int) $project->id();
  }

  /**
   * Creates a user allowed to register conductors and claim tickets.
   */
  private function createConductorUser(string $name): UserInterface {
    $role_id = 'conductor_' . str_replace('-', '_', $name);
    $this->container->get('entity_type.manager')->getStorage('user_role')
      ->create(['id' => $role_id, 'label' => $role_id])->save();
    // `administer bakers` lets the owner work in any project
    // (BbConductorOwnerAccess); ConductorOwnerAccessTest covers the rule.
    Role::load($role_id)->grantPermissions(['register bakers conductor', 'claim bakers tickets', 'administer bakers'])->save();
    $user = $this->container->get('entity_type.manager')->getStorage('user')
      ->create(['name' => $name, 'status' => 1, 'roles' => [$role_id]]);
    $this->assertInstanceOf(UserInterface::class, $user);
    $user->save();
    return $user;
  }

  /**
   * Creates the shared host row carrying the budget.
   */
  private function createMachine(UserInterface $owner, string $hostKey, int $maxParallel): BbMachineInterface {
    $machine = $this->container->get('entity_type.manager')->getStorage('bb_machine')
      ->create([
        'name' => $hostKey,
        'host_key' => $hostKey,
        'owner_user_id' => $owner->id(),
        'max_parallel' => $maxParallel,
        'current_load' => 0,
      ]);
    $this->assertInstanceOf(BbMachineInterface::class, $machine);
    $machine->save();
    return $machine;
  }

  /**
   * Creates an online conductor linked to the shared machine.
   */
  private function createConductor(UserInterface $owner, string $conductorId, BbMachineInterface $machine): BbConductorInterface {
    $conductor = $this->container->get('entity_type.manager')->getStorage('bb_conductor')
      ->create([
        'conductor_id' => $conductorId,
        'label' => $conductorId,
        'owner_user_id' => $owner->id(),
        'status' => 'online',
        'project_id' => $this->projectId,
        'states' => ['plan', 'working'],
        'machine' => $machine->id(),
        'reported_load' => 0,
        'last_seen' => $this->container->get('datetime.time')->getRequestTime(),
      ]);
    $this->assertInstanceOf(BbConductorInterface::class, $conductor);
    $conductor->save();
    return $conductor;
  }

  /**
   * Creates a claimable ticket assigned to the given conductor.
   */
  private function createAssignedTicket(string $identifier, BbConductorInterface $conductor): BbTicketInterface {
    $ticket = $this->container->get('entity_type.manager')->getStorage('bb_ticket')
      ->create([
        'identifier' => $identifier,
        'workflow' => 'bb_work',
        'title' => $identifier,
        'project_id' => $this->projectId,
      ]);
    $this->assertInstanceOf(BbTicketInterface::class, $ticket);
    $ticket->save();
    $ticket->getState()->applyTransitionById('qualify');
    $ticket->set('conductor_id', $conductor->id())->save();
    return $ticket;
  }

  /**
   * Returns the claim service.
   */
  private function claimService(): RunClaimService {
    return $this->container->get('bb_core.run_claim');
  }

  /**
   * Reloads a conductor so its machine reference sees a just-saved budget.
   */
  private function reloadConductor(BbConductorInterface $conductor): BbConductorInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_conductor');
    $storage->resetCache([$conductor->id()]);
    $this->container->get('entity_type.manager')->getStorage('bb_machine')
      ->resetCache([(int) $conductor->get('machine')->target_id]);
    $fresh = $storage->load($conductor->id());
    $this->assertInstanceOf(BbConductorInterface::class, $fresh);
    return $fresh;
  }

  /**
   * Occupants on a different machine do not consume this host's budget.
   */
  public function testOtherMachineDoesNotConsumeCapacity(): void {
    $owner = $this->createConductorUser('other-machine-owner');
    $first = $this->createConductor($owner, 'first-host', $this->createMachine($owner, 'first', 1));
    $second = $this->createConductor($owner, 'second-host', $this->createMachine($owner, 'second', 1));
    $this->claimService()->claim($this->createAssignedTicket('OTHER-FIRST', $first), $first);
    $target = $this->createAssignedTicket('OTHER-SECOND', $second);
    $this->assertSame((int) $target->id(), (int) $this->claimService()->claimNext($second)?->get('ticket_id')->target_id);
  }

  /**
   * A competing admission lock prevents count-and-mint from overlapping.
   */
  public function testConcurrentMachineAdmissionIsExcluded(): void {
    $owner = $this->createConductorUser('lock-owner');
    $machine = $this->createMachine($owner, 'locked', 1);
    $conductor = $this->createConductor($owner, 'locked-host', $machine);
    $target = $this->createAssignedTicket('LOCKED-TARGET', $conductor);
    // Kernel tests default to a null lock; use independent real lock owners.
    $this->container->set('lock', new DatabaseLockBackend($this->container->get('database')));
    $this->container->set('bb_core.run_claim', NULL);
    $peer = new DatabaseLockBackend($this->container->get('database'));
    $name = 'bb_machine:' . $machine->id();
    $this->assertTrue($peer->acquire($name));
    try {
      $this->claimService()->claim($target, $conductor);
      $this->fail('A competing claim holds the admission lock.');
    }
    catch (ClaimConflictException $e) {
      $this->assertSame('claim_conflict: machine is being claimed concurrently.', $e->getMessage());
    }
    finally {
      $peer->release($name);
    }
    $this->assertSame((int) $target->id(), (int) $this->claimService()->claimNext($conductor)?->get('ticket_id')->target_id);
    $this->assertNull($this->claimService()->claimNext($conductor));
  }

  /**
   * The identifiers of the tickets that hold a place on the machine.
   *
   * @return list<string>
   *   Ticket identifiers, sorted.
   */
  private function placed(BbMachineInterface $machine): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_ticket');
    $storage->resetCache();
    $names = array_map(
      static fn ($ticket): string => (string) $ticket->label(),
      $storage->loadMultiple($storage->getQuery()->accessCheck(FALSE)->condition('place_machine', $machine->id())->execute()),
    );
    sort($names);
    return $names;
  }

  /**
   * Reloads a ticket, so a test acts on what a claim stored.
   */
  private function reload(BbTicketInterface $ticket): BbTicketInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_ticket');
    $storage->resetCache([$ticket->id()]);
    $fresh = $storage->load($ticket->id());
    $this->assertInstanceOf(BbTicketInterface::class, $fresh);
    return $fresh;
  }

  /**
   * Moves a ticket on by one workflow transition.
   */
  private function transition(BbTicketInterface $ticket, string $transition): void {
    $fresh = $this->reload($ticket);
    $fresh->getState()->applyTransitionById($transition);
    $fresh->save();
  }

  /**
   * Asserts that claimNext() withholds a run because all places are taken.
   */
  private function assertFull(BbConductorInterface $conductor, int $places, int $capacity): void {
    $result = $this->claimService()->claimNextResult($conductor);
    $this->assertTrue($result->run === NULL, 'no run is minted');
    $this->assertInstanceOf(MachineCapacityException::class, $result->capacity);
    $this->assertSame([$places, $capacity], [$result->capacity->occupancy, $result->capacity->capacity]);
  }

  /**
   * A full machine with two taken tickets in `plan`, and its conductor.
   *
   * @return array{0: \Drupal\bb_core\Entity\BbMachineInterface, 1: \Drupal\bb_core\Entity\BbConductorInterface, 2: \Drupal\bb_core\Entity\BbTicketInterface, 3: \Drupal\bb_core\Entity\BbTicketInterface}
   *   The machine, the conductor and both tickets.
   */
  private function fullMachine(): array {
    $owner = $this->createConductorUser('full-owner');
    $machine = $this->createMachine($owner, 'full-box', 2);
    $conductor = $this->createConductor($owner, 'full-box-bakers', $machine);
    $first = $this->createAssignedTicket('FIRST', $conductor);
    $second = $this->createAssignedTicket('SECOND', $conductor);
    $this->claimService()->claim($first, $conductor);
    $this->claimService()->claim($second, $conductor);
    $this->assertSame(['FIRST', 'SECOND'], $this->placed($machine));
    return [$machine, $conductor, $first, $second];
  }

  /**
   * Two taken tickets block a third, with active runs and waiting in review.
   */
  public function testTakenTicketsBlockNewOnesAlsoInReview(): void {
    [$machine, $conductor, $first, $second] = $this->fullMachine();
    $third = $this->createAssignedTicket('THIRD', $conductor);
    $this->assertFull($conductor, 2, 2);

    foreach ([$first, $second] as $ticket) {
      $this->transition($ticket, 'to_working');
      $this->transition($ticket, 'to_review');
    }
    $this->assertCount(0, $this->container->get('bb_core.active_runs')->forTickets([$first->id(), $second->id()]));
    $this->assertFull($conductor, 2, 2);
    $this->assertSame(['FIRST', 'SECOND'], $this->placed($machine));
    $this->assertNull($this->reload($third)->get('place_machine')->target_id);
  }

  /**
   * A taken ticket gets its next run although the machine is full or above.
   */
  public function testTakenTicketRunsAgainOnFullMachine(): void {
    [$machine, $conductor, $first] = $this->fullMachine();
    $this->transition($first, 'to_working');
    $this->transition($first, 'to_review');
    $this->createAssignedTicket('NEW', $conductor)->set('priority', 1)->save();
    $this->transition($first, 'to_working');
    $machine->setMaxParallel(1)->save();

    $conductor = $this->reloadConductor($conductor);
    $run = $this->claimService()->claimNext($conductor);
    $this->assertSame((int) $first->id(), (int) $run?->get('ticket_id')->target_id);
    $this->assertFull($conductor, 2, 1);
  }

  /**
   * A taken ticket gets its next run behind any number of newer waiting ones.
   */
  public function testTakenTicketIsFoundBehindManyWaitingOnes(): void {
    [, $conductor, $first] = $this->fullMachine();
    $this->transition($first, 'to_working');
    for ($i = 1; $i <= 51; $i++) {
      $this->createAssignedTicket('WAITING-' . $i, $conductor);
    }

    $this->assertSame((int) $first->id(), (int) $this->claimService()->claimNext($conductor)?->get('ticket_id')->target_id);
    $this->assertFull($conductor, 2, 2);
  }

  /**
   * Two conductors on one machine share its places.
   */
  public function testSecondConductorSharesThePlaces(): void {
    $owner = $this->createConductorUser('budget-owner');
    $machine = $this->createMachine($owner, 'dev-box', 1);
    $shop = $this->createConductor($owner, 'cw-dev-box-shop', $machine);
    $bibb = $this->createConductor($owner, 'cw-dev-box-bibb', $machine);

    $this->claimService()->claim($this->createAssignedTicket('GL-SHOP-1', $shop), $shop);
    $this->expectException(MachineCapacityException::class);
    $this->claimService()->claim($this->createAssignedTicket('GL-BIBB-1', $bibb), $bibb);
  }

  /**
   * Freeze, done and cancel each free the place for a waiting ticket.
   */
  public function testFreezeDoneAndCancelFreeThePlace(): void {
    [$machine, $conductor, $first, $second] = $this->fullMachine();
    $third = $this->createAssignedTicket('THIRD', $conductor);
    $this->assertFull($conductor, 2, 2);

    $this->reload($first)->set('frozen', TRUE)->save();
    $this->assertSame(['SECOND'], $this->placed($machine));
    $this->assertSame((int) $third->id(), (int) $this->claimService()->claimNext($conductor)?->get('ticket_id')->target_id);

    $this->transition($second, 'to_working');
    $this->transition($second, 'finish');
    $this->assertSame(['THIRD'], $this->placed($machine));

    $this->transition($third, 'cancel');
    $this->assertSame([], $this->placed($machine));
  }

  /**
   * An unfrozen ticket waits for a free place, behind a higher priority.
   */
  public function testUnfrozenTicketNeedsFreePlace(): void {
    [$machine, $conductor, $first, $second] = $this->fullMachine();
    $urgent = $this->createAssignedTicket('URGENT', $conductor);
    $urgent->set('priority', 1)->save();
    $this->reload($first)->set('frozen', TRUE)->save();
    $this->reload($first)->set('frozen', FALSE)->save();
    $this->assertSame(['SECOND'], $this->placed($machine), 'unfreezing takes no place');

    $this->assertSame((int) $urgent->id(), (int) $this->claimService()->claimNext($conductor)?->get('ticket_id')->target_id);
    $this->assertFull($conductor, 2, 2);

    $this->transition($second, 'cancel');
    $this->assertSame((int) $first->id(), (int) $this->claimService()->claimNext($conductor)?->get('ticket_id')->target_id);
    $this->assertSame(['FIRST', 'URGENT'], $this->placed($machine));
  }

  /**
   * A claim that expired before its run started keeps the ticket's place.
   */
  public function testExpiredClaimKeepsThePlace(): void {
    $owner = $this->createConductorUser('budget-owner-expiry');
    $machine = $this->createMachine($owner, 'expiry-box', 1);
    $crashed = $this->createConductor($owner, 'cw-expiry-box-crashed', $machine);
    $healthy = $this->createConductor($owner, 'cw-expiry-box-healthy', $machine);

    $run = $this->claimService()->claim($this->createAssignedTicket('CRASHED', $crashed), $crashed);
    $run->setRunState('expired')->save();
    $this->createAssignedTicket('HEALTHY', $healthy);

    $this->assertFull($healthy, 1, 1);
    $this->assertSame(['CRASHED'], $this->placed($machine));
  }

  /**
   * A ticket moved to another machine changes its place with the new claim.
   */
  public function testMovedTicketChangesPlaceWithTheNewClaim(): void {
    $owner = $this->createConductorUser('move-owner');
    $old = $this->createMachine($owner, 'old-box', 1);
    $new = $this->createMachine($owner, 'new-box', 1);
    $from = $this->createConductor($owner, 'old-box-bakers', $old);
    $to = $this->createConductor($owner, 'new-box-bakers', $new);
    $ticket = $this->createAssignedTicket('MOVED', $from);
    $this->claimService()->claim($ticket, $from);

    $this->reload($ticket)->set('conductor_id', $to->id())->save();
    $this->assertSame(['MOVED'], $this->placed($old));

    $this->claimService()->claim($ticket, $to);
    $this->assertSame([], $this->placed($old));
    $this->assertSame(['MOVED'], $this->placed($new));
  }

  /**
   * A save of a ticket loaded before the claim does not lose the place.
   */
  public function testStaleSaveKeepsThePlace(): void {
    $owner = $this->createConductorUser('stale-owner');
    $machine = $this->createMachine($owner, 'stale-box', 1);
    $conductor = $this->createConductor($owner, 'stale-box-bakers', $machine);
    $stale = $this->createAssignedTicket('STALE', $conductor);
    $changed = (int) $stale->get('changed')->value;
    $this->claimService()->claim($stale, $conductor);
    $this->assertSame($changed, (int) $this->reload($stale)->get('changed')->value, 'taking a place is no edit');

    $stale->set('title', 'STALE')->save();
    $this->assertSame(['STALE'], $this->placed($machine));
  }

  /**
   * The machine counts its taken tickets, whatever load it last reported.
   */
  public function testMachineCountsTakenTickets(): void {
    [$machine, , $first] = $this->fullMachine();
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_machine');
    $taken = static function () use ($storage, $machine): int {
      $storage->resetCache();
      $fresh = $storage->load($machine->id());
      assert($fresh instanceof BbMachineInterface);
      return $fresh->getTicketsTaken();
    };
    $this->assertSame(2, $taken());
    $this->reload($first)->set('frozen', TRUE)->save();
    $this->assertSame(1, $taken());
  }

  /**
   * No client writes the place, an administrator included.
   */
  public function testPlaceIsServerOwned(): void {
    [, , $first] = $this->fullMachine();
    $admin = $this->createConductorUser('place-admin');
    $this->assertFalse($this->reload($first)->get('place_machine')->access('edit', $admin));
  }

  /**
   * An owner budget raise admits a later claim.
   *
   * Lowering below usage refuses new tickets and keeps the taken ones.
   */
  public function testOwnerBudgetEditThenLowerBelowUsage(): void {
    $owner = $this->createConductorUser('budget-edit-owner');
    $machine = $this->createMachine($owner, 'edit-box', 1);
    $conductor = $this->createConductor($owner, 'cw-edit-box-bakers', $machine);

    $this->claimService()->claim($this->createAssignedTicket('EDIT-1', $conductor), $conductor);

    $machine->setMaxParallel(2)->save();
    $conductor = $this->reloadConductor($conductor);
    $this->claimService()->claim($this->createAssignedTicket('EDIT-2', $conductor), $conductor);

    $machine->setMaxParallel(1)->save();
    $conductor = $this->reloadConductor($conductor);
    $this->createAssignedTicket('EDIT-3', $conductor);
    $this->assertFull($conductor, 2, 1);
    $this->assertSame(['EDIT-1', 'EDIT-2'], $this->placed($machine));
  }

}
