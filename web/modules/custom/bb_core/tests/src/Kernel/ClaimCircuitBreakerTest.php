<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Cache\Cache;
use Drupal\bb_core\Claim\ClaimConflictException;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Entity\TicketRun;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Verifies the failed-run re-claim circuit breaker (BB-149, AC-4).
 *
 * After one consecutive `failed` run a ticket waits 2 min, after two 10 min;
 * the third stops it until a restart, a retry or a non-failed run. The
 * thresholds are FailedRunCircuitBreaker constants, not configuration.
 */
#[Group('bb_core')]
final class ClaimCircuitBreakerTest extends ClaimKernelTestBase {

  /**
   * Seeds a failed run whose `changed` timestamp is set to $changed.
   */
  private function seedFailedRun(BbTicketInterface $ticket, int $changed): TicketRun {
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
   * The third consecutive failure stops the ticket, however long ago it was.
   */
  public function testStoppedAfterThirdFailure(): void {
    $ticket = $this->seedAssignedTicket('plan');
    for ($i = 0; $i < 3; $i++) {
      $this->seedFailedRun($ticket, $this->now() - 86400);
    }
    $ticket = $this->reloadTicket($ticket);
    $breaker = $this->container->get('bb_core.failed_run_circuit_breaker');
    $this->assertTrue($breaker->isTripped($ticket));
    $this->assertNull($breaker->retryAt($ticket), 'A stopped ticket has no next attempt.');
    $this->expectException(ClaimConflictException::class);
    $this->claimService->claim($ticket, $this->conductor);
  }

  /**
   * One or two failures wait before the next attempt, then free the claim.
   */
  #[DataProvider('delays')]
  public function testFailuresWaitBeforeTheNextAttempt(int $failures, int $delay): void {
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
      '1 failure' => [1, 120],
      '2 failures' => [2, 600],
    ];
  }

  /**
   * A non-failed newest run ends the streak, so the ticket stays claimable.
   */
  public function testClaimableWhenTheNewestRunDidNotFail(): void {
    $ticket = $this->seedAssignedTicket('plan');
    $this->seedFailedRun($ticket, $this->now() - 300);
    $this->seedFailedRun($ticket, $this->now() - 200);
    $done = $this->seedRun($ticket, 'plan', 'done');
    $this->container->get('database')->update('bb_run')
      ->fields(['changed' => $this->now() - 100])
      ->condition('id', $done->id())
      ->execute();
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
    $this->assertSame((int) $ticket->id(), (int) $run->get('ticket_id')->target_id);
    $this->assertSame('claimed', $run->getRunState());
  }

  /**
   * Failures after a retry count from one again: the third stops anew.
   */
  public function testThreeFailuresAfterRetryStopAgain(): void {
    $ticket = $this->seedAssignedTicket('plan');
    for ($i = 0; $i < 3; $i++) {
      $this->seedFailedRun($ticket, $this->now() - 60);
    }
    $this->container->get('bb_core.ticket_retry')->request($ticket);
    $breaker = $this->container->get('bb_core.failed_run_circuit_breaker');
    $this->assertFalse($breaker->isTripped($this->reloadTicket($ticket)));

    // Two new failures only wait: the older ones no longer count.
    $this->seedFailedRun($ticket, $this->now() + 1);
    $this->seedFailedRun($ticket, $this->now() + 2);
    $this->assertSame($this->now() + 2 + 600, $breaker->retryAt($this->reloadTicket($ticket)));
    $this->seedFailedRun($ticket, $this->now() + 3);
    $this->assertTrue($breaker->isTripped($this->reloadTicket($ticket)));
    $this->assertNull($breaker->retryAt($this->reloadTicket($ticket)));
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
