<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\bb_core\Conductor\MachineRemovalGuard;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests what blocks removing a machine and whether it has history.
 */
#[Group('bb_core')]
final class MachineRemovalGuardTest extends ClaimKernelTestBase {

  /**
   * The machine carrying the shared conductor.
   */
  private BbMachineInterface $machine;

  /**
   * The guard under test.
   */
  private MachineRemovalGuard $guard;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_machine');
    $machine = $this->container->get('entity_type.manager')->getStorage('bb_machine')->create([
      'name' => 'retired box',
      'host_key' => 'retired-box',
      'max_parallel' => 5,
      'owner_user_id' => $this->conductor->get('owner_user_id')->target_id,
    ]);
    self::assertInstanceOf(BbMachineInterface::class, $machine);
    $machine->save();
    $this->machine = $machine;
    $this->conductor->set('machine', $machine->id())->set('status', 'offline')->save();
    $this->guard = $this->container->get('bb_core.machine_removal_guard');
  }

  /**
   * An offline conductor without runs or tickets blocks nothing.
   */
  public function testIdleMachineHasNoBlockersAndNoHistory(): void {
    self::assertSame([], $this->guard->blockers($this->machine));
    self::assertFalse($this->guard->hasHistory($this->machine));
    self::assertSame([(int) $this->conductor->id()], array_map(
      static fn (BbConductorInterface $conductor): int => (int) $conductor->id(),
      array_values($this->guard->conductors($this->machine)),
    ));
  }

  /**
   * An online conductor blocks.
   */
  public function testOnlineConductorBlocks(): void {
    $this->conductor->set('status', 'online')->save();
    self::assertSame(['node-base'], $this->blockerLabels());
  }

  /**
   * A running run, or a claim within its lease, blocks and is history.
   */
  public function testLiveRunBlocks(): void {
    $ticket = $this->seedAssignedTicket('working');
    $run = $this->seedRun($ticket, 'working', 'running');
    self::assertSame(['node-base'], $this->blockerLabels());
    self::assertTrue($this->guard->hasHistory($this->machine));

    $run->set('state', 'claimed')->save();
    self::assertSame(['node-base'], $this->blockerLabels());
  }

  /**
   * A claim without a lease never lapses, so it blocks.
   */
  public function testClaimWithoutLeaseBlocks(): void {
    $run = $this->seedRun($this->seedAssignedTicket('working'), 'working', 'claimed');
    foreach ([0, NULL] as $lease) {
      $run->set('claim_expires_at', $lease)->save();
      self::assertSame(['node-base'], $this->blockerLabels());
    }
  }

  /**
   * A lease-expired claim is dead: it does not block, but it is history.
   */
  public function testExpiredClaimDoesNotBlock(): void {
    $ticket = $this->seedAssignedTicket('working');
    $now = $this->container->get('datetime.time')->getRequestTime();
    $this->seedRun($ticket, 'working', 'claimed', $now - 60);
    self::assertSame([], $this->guard->blockers($this->machine));
    self::assertTrue($this->guard->hasHistory($this->machine));
  }

  /**
   * A ticket assigned to a conductor is history even without a run.
   */
  public function testAssignedTicketIsHistory(): void {
    $this->seedAssignedTicket('plan');
    self::assertSame([], $this->guard->blockers($this->machine));
    self::assertTrue($this->guard->hasHistory($this->machine));
  }

  /**
   * Another machine's conductor neither blocks nor counts as history.
   */
  public function testOtherMachineIsIgnored(): void {
    $owner = $this->conductor->get('owner_user_id')->entity;
    self::assertInstanceOf(UserInterface::class, $owner);
    $other = $this->createConductor($owner, 'elsewhere');
    self::assertSame('online', $other->getStatus());
    $this->seedAssignedTicket('plan');
    $this->conductor->set('machine', NULL)->save();
    self::assertSame([], $this->guard->blockers($this->machine));
    self::assertFalse($this->guard->hasHistory($this->machine));
  }

  /**
   * The blocking conductors' labels.
   *
   * @return list<string>
   *   Labels.
   */
  private function blockerLabels(): array {
    return array_values(array_map(
      static fn (BbConductorInterface $conductor): string => (string) $conductor->label(),
      $this->guard->blockers($this->machine),
    ));
  }

  /**
   * Account deletion turns the machine and each of its runners off.
   */
  public function testDisableTurnsMachineAndRunnersOff(): void {
    $this->guard->disable($this->machine);
    $etm = $this->container->get('entity_type.manager');
    $machine = $etm->getStorage('bb_machine')->loadUnchanged($this->machine->id());
    $conductor = $etm->getStorage('bb_conductor')->loadUnchanged($this->conductor->id());
    self::assertInstanceOf(BbMachineInterface::class, $machine);
    self::assertInstanceOf(BbConductorInterface::class, $conductor);
    self::assertFalse($machine->isPublished());
    self::assertFalse($conductor->isPublished());
  }

}
