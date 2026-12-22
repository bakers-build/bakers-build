<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\bb_core\Derive\TicketRunDeriver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * A ticket's status, runner and "since" come from its newest active run.
 */
#[Group('bb_core')]
final class TicketRunDeriverTest extends ClaimKernelTestBase {

  /**
   * Status, runner and "since" follow the active run.
   *
   * @param string $state
   *   The run state.
   * @param int|null $lease
   *   The lease end relative to now, NULL for none.
   * @param bool $active
   *   Whether the ticket shows the run.
   */
  #[DataProvider('leases')]
  public function testRunFactsFollowTheActiveRun(string $state, ?int $lease, bool $active): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $ticket = $this->seedAssignedTicket('working');
    $this->seedRun($ticket, 'working', $state)
      ->set('claim_expires_at', $lease === NULL ? NULL : $now + $lease)
      ->set('started_at', $now - 1320)
      ->save();

    $deriver = $this->deriver();
    $deriver->invalidate((int) $ticket->id());
    self::assertSame($active ? 'running' : 'idle', $deriver->derivedStatus($ticket));
    self::assertSame($active ? 'node-base' : '', $deriver->claimMachine($ticket));
    self::assertSame($active ? '22 min' : '', $deriver->sinceLabel($ticket));
  }

  /**
   * Run states and leases.
   *
   * @return array<string, array{string, int|null, bool}>
   *   State, lease and whether the run is active.
   */
  public static function leases(): array {
    return [
      'lapsed claim' => ['claimed', -1, FALSE],
      'claim ending now' => ['claimed', 0, TRUE],
      'running past its lease' => ['running', -600, TRUE],
      'running without a lease' => ['running', NULL, TRUE],
      'done' => ['done', 600, FALSE],
    ];
  }

  /**
   * The newest active run wins, however long an older lease is.
   */
  public function testNewestActiveRunWins(): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $ticket = $this->seedAssignedTicket('working');
    $this->seedRun($ticket, 'working', 'running', $now + 3600);
    $newest = $this->seedRun($ticket, 'working', 'running', $now + 60);
    $this->seedRun($ticket, 'working', 'done');

    $deriver = $this->deriver();
    $deriver->invalidate((int) $ticket->id());
    self::assertSame((int) $newest->id(), (int) $deriver->latestActiveRun($ticket)?->id());
  }

  /**
   * The service under test.
   */
  private function deriver(): TicketRunDeriver {
    return $this->container->get('bb_core.ticket_run_deriver');
  }

}
