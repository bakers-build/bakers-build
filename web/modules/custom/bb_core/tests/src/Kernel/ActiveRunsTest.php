<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Run\ActiveRuns;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Which runs are active, and which can still be ended.
 *
 * A lapsed claim is not active, but it is still open.
 */
#[Group('bb_core')]
final class ActiveRunsTest extends ClaimKernelTestBase {

  /**
   * The service under test.
   */
  private ActiveRuns $activeRuns;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_machine');
    $this->activeRuns = $this->container->get('bb_core.active_runs');
  }

  /**
   * Query and loaded run agree on what is active; open also holds lapsed ones.
   *
   * @param string $state
   *   The run state.
   * @param int|null $lease
   *   The lease end relative to now, 0 for the zero lease, NULL for none.
   * @param bool $active
   *   Whether the run is active.
   * @param bool $open
   *   Whether the run can still be ended.
   */
  #[DataProvider('runs')]
  public function testActiveAndOpen(string $state, ?int $lease, bool $active, bool $open): void {
    $ticket = $this->seedAssignedTicket('working');
    $run = $this->seedRun($ticket, 'working', $state);
    $now = $this->container->get('datetime.time')->getRequestTime();
    $run->set('claim_expires_at', $lease === NULL || $lease === 0 ? $lease : $now + $lease)->save();
    $run = $this->reloadRun($run);
    $machine = $this->machineOf($this->conductor, 'box');
    $id = (int) $run->id();

    self::assertSame($active, $this->activeRuns->isActive($run));
    self::assertSame($active, $this->activeRuns->has($ticket));
    self::assertSame($active ? [(int) $ticket->id() => [$id]] : [], array_map($this->ids(...), $this->activeRuns->forTickets([(int) $ticket->id()])));
    self::assertSame($active ? [$id] : [], $this->ids($this->activeRuns->onMachine($machine)));
    self::assertSame($open ? [$id] : [], $this->ids($this->activeRuns->openRuns($ticket)));
    self::assertSame($open ? [$id] : [], $this->ids($this->activeRuns->openOnMachine($machine)));
  }

  /**
   * Run states and leases.
   *
   * @return array<string, array{string, int|null, bool, bool}>
   *   State, lease, active and open. A lease of 1 ends in a second.
   */
  public static function runs(): array {
    return [
      'claimed in its lease' => ['claimed', 600, TRUE, TRUE],
      'claimed, lease zero' => ['claimed', 0, TRUE, TRUE],
      'claimed, no lease' => ['claimed', NULL, TRUE, TRUE],
      'claimed, lapsed' => ['claimed', -1, FALSE, TRUE],
      'running' => ['running', 600, TRUE, TRUE],
      'running past its lease' => ['running', -600, TRUE, TRUE],
      'done' => ['done', 600, FALSE, FALSE],
      'expired' => ['expired', 600, FALSE, FALSE],
      'failed' => ['failed', NULL, FALSE, FALSE],
      'cancelled' => ['cancelled', 0, FALSE, FALSE],
    ];
  }

  /**
   * A lease that ends exactly now is still active.
   */
  public function testLeaseEndingNowIsActive(): void {
    $ticket = $this->seedAssignedTicket('working');
    $run = $this->seedRun($ticket, 'working', 'claimed', $this->container->get('datetime.time')->getRequestTime());
    self::assertTrue($this->activeRuns->isActive($run));
    self::assertTrue($this->activeRuns->has($ticket));
  }

  /**
   * Each ticket gets its own runs; one without an active run has no entry.
   */
  public function testForTicketsGroupsByTicket(): void {
    [$first, $second, $idle, $left_out] = array_map(fn (): BbTicketInterface => $this->seedAssignedTicket('working'), range(1, 4));
    $runs = [
      $this->seedRun($first, 'working', 'running'),
      $this->seedRun($first, 'working', 'claimed'),
      $this->seedRun($second, 'working', 'running'),
    ];
    $this->seedRun($idle, 'working', 'done');
    $this->seedRun($left_out, 'working', 'running');

    $found = $this->activeRuns->forTickets([(int) $first->id(), (int) $second->id(), (int) $idle->id()]);

    ksort($found);
    self::assertSame([
      (int) $first->id() => $this->ids([$runs[0], $runs[1]]),
      (int) $second->id() => $this->ids([$runs[2]]),
    ], array_map($this->ids(...), $found));
    self::assertSame([], $this->activeRuns->forTickets([]));
  }

  /**
   * Another machine's runs do not count, nor does the excepted conductor's.
   */
  public function testOtherMachineAndExceptedConductor(): void {
    $ticket = $this->seedAssignedTicket('working');
    $here = $this->seedRun($ticket, 'working', 'running');
    $owner = $this->conductor->get('owner_user_id')->entity;
    assert($owner instanceof UserInterface);
    $other = $this->createConductor($owner, 'node-other');
    $there = $this->seedRun($ticket, 'working', 'running');
    $there->set('conductor_id', $other->id())->save();
    $box = $this->machineOf($this->conductor, 'box');
    $laptop = $this->machineOf($other, 'laptop');

    self::assertSame($this->ids([$here]), $this->ids($this->activeRuns->onMachine($box)));
    self::assertSame($this->ids([$there]), $this->ids($this->activeRuns->openOnMachine($laptop)));
    self::assertSame($this->ids([$there]), $this->ids($this->activeRuns->openRuns($ticket, (int) $this->conductor->id())));
  }

  /**
   * Puts the conductor on a new machine.
   */
  private function machineOf(BbConductorInterface $conductor, string $name): BbMachineInterface {
    $machine = $this->container->get('entity_type.manager')->getStorage('bb_machine')->create([
      'name' => $name,
      'host_key' => $name,
      'owner_user_id' => $conductor->get('owner_user_id')->target_id,
      'max_parallel' => 5,
    ]);
    assert($machine instanceof BbMachineInterface);
    $machine->save();
    $conductor->set('machine', $machine->id())->save();
    return $machine;
  }

  /**
   * The sorted ids of these runs.
   *
   * @param array<\Drupal\bb_core\Entity\BbRunInterface> $runs
   *   The runs.
   *
   * @return list<int>
   *   Their ids.
   */
  private function ids(array $runs): array {
    $ids = array_map(static fn (BbRunInterface $run): int => (int) $run->id(), array_values($runs));
    sort($ids);
    return $ids;
  }

}
