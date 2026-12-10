<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Cache\Cache;
use Drupal\bb_core\Claim\ClaimConflictException;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Verifies the failed-run re-claim circuit breaker (BB-149, AC-4).
 *
 * From the third consecutive `failed` run a ticket waits 4 min after the
 * newest, doubling per further failure up to two hours; it self-heals once the
 * wait elapses or a non-failed run appears. The thresholds are
 * FailedRunCircuitBreaker constants, not configuration.
 */
#[Group('bb_core')]
final class ClaimCircuitBreakerTest extends ClaimKernelTestBase {

  /**
   * Seeds a failed run whose `changed` timestamp is set to $changed.
   */
  private function seedFailedRun(BbTicketInterface $ticket, int $changed): BbRunInterface {
    $run = $this->seedRun($ticket, 'plan', 'failed');
    // `changed` is set to request-time on save; override it directly so the
    // test controls the circuit-breaker window without touching the clock.
    $this->container->get('database')->update('bb_run')
      ->fields(['changed' => $changed])
      ->condition('id', $run->id())
      ->execute();
    return $this->reloadRun($run);
  }

  /**
   * The current request time, for building relative `changed` timestamps.
   */
  private function now(): int {
    return $this->container->get('datetime.time')->getRequestTime();
  }

  /**
   * Cap consecutive failures inside the window → the ticket is parked.
   */
  public function testParkedAfterCapFailuresInsideWindow(): void {
    $ticket = $this->seedAssignedTicket('plan');
    for ($i = 0; $i < 3; $i++) {
      $this->seedFailedRun($ticket, $this->now() - 60);
    }
    $this->expectException(ClaimConflictException::class);
    $this->claimService->claim($this->reloadTicket($ticket), $this->conductor);
  }

  /**
   * A burst of three failures within seconds waits minutes, not two hours.
   */
  public function testBurstOfFailuresIsClaimableWithinFifteenMinutes(): void {
    $ticket = $this->seedAssignedTicket('plan');
    // Three dispatches failed within 16 s; the last one 15 min ago.
    foreach ([916, 908, 900] as $ago) {
      $this->seedFailedRun($ticket, $this->now() - $ago);
    }
    $run = $this->claimService->claim($this->reloadTicket($ticket), $this->conductor);
    $this->assertSame('claimed', $run->getRunState());
  }

  /**
   * Each further consecutive failure doubles the wait, capped at two hours.
   */
  #[DataProvider('delays')]
  public function testDelayGrowsPerConsecutiveFailure(int $failures, int $delay): void {
    $breaker = $this->container->get('bb_core.failed_run_circuit_breaker');
    // Newest failure one second short of the delay: still waiting.
    $ticket = $this->seedAssignedTicket('plan');
    for ($i = 0; $i < $failures; $i++) {
      $this->seedFailedRun($ticket, $this->now() - $delay + 1);
    }
    $ticket = $this->reloadTicket($ticket);
    $this->assertSame($this->now() + 1, $breaker->retryAt($ticket));
    $this->assertTrue($breaker->isTripped($ticket));
    // Newest failure exactly the delay ago: claimable.
    $ticket = $this->seedAssignedTicket('plan');
    for ($i = 0; $i < $failures; $i++) {
      $this->seedFailedRun($ticket, $this->now() - $delay);
    }
    $run = $this->claimService->claim($this->reloadTicket($ticket), $this->conductor);
    $this->assertSame('claimed', $run->getRunState());
  }

  /**
   * Consecutive failures and the wait after the newest, in seconds.
   *
   * @return array<string, array{int, int}>
   *   One case per failure count.
   */
  public static function delays(): array {
    return [
      '3 failures' => [3, 240],
      '4 failures' => [4, 480],
      '5 failures' => [5, 960],
      '6 failures' => [6, 1920],
      '7 failures' => [7, 3840],
      '8 failures' => [8, 7200],
      '9 failures' => [9, 7200],
    ];
  }

  /**
   * Newest failure older than the window → the ticket is claimable again.
   */
  public function testClaimableWhenNewestFailurePastWindow(): void {
    $ticket = $this->seedAssignedTicket('plan');
    // All three failed, but the newest is > 7200s old (default window).
    for ($i = 0; $i < 3; $i++) {
      $this->seedFailedRun($ticket, $this->now() - 10800);
    }
    $run = $this->claimService->claim($this->reloadTicket($ticket), $this->conductor);
    $this->assertSame('claimed', $run->getRunState());
  }

  /**
   * Fewer than cap failures → the ticket stays claimable.
   */
  public function testClaimableBelowCap(): void {
    $ticket = $this->seedAssignedTicket('plan');
    // Only two failed runs (cap is 3).
    $this->seedFailedRun($ticket, $this->now() - 300);
    $this->seedFailedRun($ticket, $this->now() - 300);
    $run = $this->claimService->claim($this->reloadTicket($ticket), $this->conductor);
    $this->assertSame('claimed', $run->getRunState());
  }

  /**
   * A non-failed run among the most-recent cap → claimable (progress was made).
   */
  public function testClaimableWithMixedRecentRuns(): void {
    $ticket = $this->seedAssignedTicket('plan');
    // A done run, then two failures — the newest three are not all failed.
    $done = $this->seedRun($ticket, 'plan', 'done');
    $this->container->get('database')->update('bb_run')
      ->fields(['changed' => $this->now() - 200])
      ->condition('id', $done->id())
      ->execute();
    $this->seedFailedRun($ticket, $this->now() - 100);
    $this->seedFailedRun($ticket, $this->now() - 50);
    $run = $this->claimService->claim($this->reloadTicket($ticket), $this->conductor);
    $this->assertSame('claimed', $run->getRunState());
  }

  /**
   * A retry lifts a tripped breaker, so the conductor claims the ticket again.
   */
  public function testRetryLiftsTrippedBreaker(): void {
    $ticket = $this->seedAssignedTicket('plan');
    for ($i = 0; $i < 3; $i++) {
      $this->seedFailedRun($ticket, $this->now() - 60);
    }
    $breaker = $this->container->get('bb_core.failed_run_circuit_breaker');
    $this->assertTrue($breaker->isTripped($this->reloadTicket($ticket)));

    $this->container->get('bb_core.ticket_retry')->request($ticket);

    $this->assertFalse($breaker->isTripped($this->reloadTicket($ticket)));
    $run = $this->claimService->claimNext($this->conductor);
    $this->assertNotNull($run);
    $this->assertSame((int) $ticket->id(), $run->getTicketId());
    $this->assertSame('claimed', $run->getRunState());
  }

  /**
   * Failures after a retry count again: three of them trip the breaker anew.
   */
  public function testThreeFailuresAfterRetryTripAgain(): void {
    $ticket = $this->seedAssignedTicket('plan');
    for ($i = 0; $i < 3; $i++) {
      $this->seedFailedRun($ticket, $this->now() - 60);
    }
    $this->container->get('bb_core.ticket_retry')->request($ticket);
    $breaker = $this->container->get('bb_core.failed_run_circuit_breaker');

    // Two new failures are below the cap: the older ones no longer count.
    $this->seedFailedRun($ticket, $this->now() + 1);
    $this->seedFailedRun($ticket, $this->now() + 2);
    $this->assertFalse($breaker->isTripped($this->reloadTicket($ticket)));
    $this->seedFailedRun($ticket, $this->now() + 3);
    $this->assertTrue($breaker->isTripped($this->reloadTicket($ticket)));
  }

  /**
   * A retry invalidates the ticket's cache tag, so a cached stall reason goes.
   */
  public function testRetryInvalidatesTheTicketCacheTags(): void {
    $ticket = $this->seedAssignedTicket('plan');
    $tags = $ticket->getCacheTagsToInvalidate();
    $this->assertNotEmpty($tags);
    $cache = $this->container->get('cache.default');
    $cache->set('stall-reason-render', 'failing', Cache::PERMANENT, $tags);
    $this->assertNotFalse($cache->get('stall-reason-render'));

    $this->container->get('bb_core.ticket_retry')->request($ticket);

    $this->assertFalse($cache->get('stall-reason-render'));
  }

}
