<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\bb_core\Claim\TicketStallReason;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\Core\Cache\Cache;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\jsonapi\Normalizer\Value\CacheableNormalization;
use Drupal\jsonapi\ResourceType\ResourceType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the stall-reason resolver (BB-302, AC-8).
 *
 * The operator-facing labels plus the fixed priority between them: frozen >
 * blocked > thread open > no conductor > failing, with a live run short-circuiting to no
 * reason at all. `running` is live regardless of lease; `claimed` only with a
 * live lease.
 */
#[Group('bb_core')]
final class TicketStallReasonTest extends ClaimKernelTestBase {

  use ThreadTestTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og', 'file', 'image',
    'link', 'text', 'filter', 'serialization', 'jsonapi', 'bb_core',
  ];

  /**
   * The resolver under test.
   */
  private TicketStallReason $reasons;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->reasons = $this->container->get('bb_core.ticket_stall_reason');
  }

  /**
   * A healthy assigned ticket is not standing still.
   */
  public function testAssignedTicketHasNoReason(): void {
    $ticket = $this->seedAssignedTicket('working');
    self::assertSame('', $this->reasons->reasonFor($ticket));
  }

  /**
   * A classified ticket with no conductor names that.
   */
  public function testUnassignedClassifiedTicket(): void {
    $ticket = $this->seedUnassignedTicket();
    self::assertSame('no conductor', $this->reasons->reasonFor($ticket));
  }

  /**
   * An unclassified ticket is not standing still for want of a conductor.
   */
  public function testUnclassifiedTicketIsNotUnassigned(): void {
    $ticket = $this->seedUnclassifiedTicket();
    self::assertSame('', $this->reasons->reasonFor($ticket));
  }

  /**
   * Open blockers are named.
   */
  public function testBlockedTicket(): void {
    $ticket = $this->seedBlockedTicket($this->seedAssignedTicket('working', 'GL-STALL-BLOCKER'));
    self::assertSame('blocked', $this->reasons->reasonFor($ticket));
  }

  /**
   * An open thread on the ticket's branch is named.
   */
  public function testTicketBehindAnOpenThread(): void {
    $thread = $this->waitingWorktreeThread();
    $ticket = $this->seedAssignedTicket('working');
    self::assertSame('', $this->reasons->reasonFor($ticket));
    $ticket->set('branch_name', $thread->get('branch_name')->value)->save();
    self::assertSame('thread open', $this->reasons->reasonFor($ticket));
    self::assertSame('thread still open', TicketStallReason::label('thread open'));
    self::assertContains('bb_thread_list', TicketStallReason::cacheability($ticket)->getCacheTags());

    $this->threads()->end($thread, $this->runnerOwner());
    self::assertSame('', $this->reasons->reasonFor($ticket));
  }

  /**
   * A tripped circuit breaker is named.
   */
  public function testBreakerTicket(): void {
    $ticket = $this->seedAssignedTicket('plan');
    $this->tripTheBreaker($ticket);
    self::assertSame('failing', $this->reasons->reasonFor($this->reloadTicket($ticket)));
  }

  /**
   * A waiting failing stall names when the next attempt can happen, uncached.
   */
  public function testFailingBadgeNamesTheNextAttempt(): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $ticket = $this->seedAssignedTicket('plan');
    // One failure 30 s ago: the next attempt is in 90 s, mid-"1 minute".
    $this->tripTheBreaker($ticket, 1);
    $ticket = $this->reloadTicket($ticket);
    self::assertSame('failing', $this->reasons->reasonFor($ticket));
    $retry_at = $now - 30 + 120;
    self::assertSame($retry_at, (int) $ticket->get('retry_at')->value);
    self::assertSame($retry_at, TicketStallReason::stamp($ticket));

    $badge = TicketStallReason::badge('failing', TicketStallReason::stamp($ticket));
    self::assertSame('failing', $badge['label']);
    self::assertSame('in 1 minute', $badge['suffix']);
    self::assertArrayHasKey('suffix_datetime', $badge);
    self::assertArrayHasKey('suffix_title', $badge);
    self::assertSame($retry_at, (new \DateTimeImmutable($badge['suffix_datetime']))->getTimestamp());
    self::assertSame(0, TicketStallReason::cacheability($ticket)->getCacheMaxAge(), 'A relative label is uncacheable, like a freeze age.');
  }

  /**
   * The next attempt ends with time alone, so JSON:API must not cache it.
   */
  public function testJsonApiDoesNotCacheTheNextAttempt(): void {
    $ticket = $this->seedAssignedTicket('plan');
    $this->tripTheBreaker($ticket, 1);
    $normalization = $this->normalizeForJsonApi($this->reloadTicket($ticket));
    $retry_at = $normalization->getNormalization()['attributes']['retry_at'] ?? NULL;
    self::assertIsString($retry_at);
    self::assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::RFC3339, $retry_at));
    self::assertSame(0, $normalization->getCacheMaxAge());
  }

  /**
   * A ticket without a pending wait keeps its JSON:API normalization cacheable.
   */
  public function testJsonApiCachesHealthyTicket(): void {
    $ticket = $this->seedAssignedTicket('plan');
    self::assertSame(Cache::PERMANENT, $this->normalizeForJsonApi($ticket)->getCacheMaxAge());
  }

  /**
   * A stopped ticket has no next attempt, so its failing stall names no time.
   */
  public function testStoppedTicketNamesNoNextAttempt(): void {
    $ticket = $this->seedAssignedTicket('plan');
    $this->tripTheBreaker($ticket);
    $ticket = $this->reloadTicket($ticket);
    self::assertNull($ticket->get('retry_at')->value);
    self::assertNull(TicketStallReason::stamp($ticket));
    $badge = TicketStallReason::badge('failing', TicketStallReason::stamp($ticket));
    self::assertSame('', $badge['suffix']);
    self::assertArrayNotHasKey('suffix_datetime', $badge);
  }

  /**
   * A ticket that is not waiting on failed runs carries no retry time.
   */
  public function testHealthyTicketHasNoRetryTime(): void {
    $ticket = $this->seedAssignedTicket('plan');
    self::assertNull($ticket->get('retry_at')->value);
    self::assertNull(TicketStallReason::stamp($ticket));
  }

  /**
   * The stall badge uses the wait tone so the reason is visible.
   */
  public function testStallBadgeUsesTheWaitTone(): void {
    self::assertSame(
      [
        'label' => 'frozen',
        'tone' => 'wait',
        'dot' => TRUE,
        'icon' => '',
        'suffix' => '',
      ],
      TicketStallReason::badge('frozen'),
    );
  }

  /**
   * A frozen stall carries the hold's age as the badge suffix.
   */
  public function testFrozenBadgeSuffixNamesWhenTheHoldStarted(): void {
    $started = $this->container->get('datetime.time')->getRequestTime() - 120;
    $badge = TicketStallReason::badge('frozen', $started);
    self::assertSame('frozen', $badge['label']);
    self::assertSame('2 minutes ago', $badge['suffix']);
    self::assertArrayHasKey('suffix_datetime', $badge);
    self::assertArrayHasKey('suffix_title', $badge);
    self::assertSame($started, (new \DateTimeImmutable($badge['suffix_datetime']))->getTimestamp());
    self::assertMatchesRegularExpression('/^[A-Z][a-z]{2}, \d{1,2} [A-Z][a-z]{2} \d{4}, \d{2}:\d{2} \S+$/', $badge['suffix_title']);
    self::assertSame(
      'just now',
      TicketStallReason::badge(
        'frozen',
        $this->container->get('datetime.time')->getRequestTime(),
      )['suffix'],
    );
    self::assertSame(
      '',
      TicketStallReason::badge('blocked', $started)['suffix'],
      'Only a frozen stall carries the timestamp.',
    );
  }

  /**
   * Freeze wins over every other reason.
   */
  public function testFrozenWinsOverBlocked(): void {
    $ticket = $this->seedBlockedTicket($this->seedAssignedTicket('working', 'GL-STALL-P-BLOCKER'));
    $ticket->setFrozen(TRUE)->save();
    self::assertSame('frozen', $this->reasons->reasonFor($ticket));
  }

  /**
   * Open blockers win over a missing conductor.
   */
  public function testBlockedWinsOverUnassigned(): void {
    $blocker = $this->seedAssignedTicket('working', 'GL-STALL-B-U-BLOCKER');
    $ticket = $this->seedBlockedTicket($blocker, $this->seedUnassignedTicket());
    self::assertSame('blocked', $this->reasons->reasonFor($ticket));
  }

  /**
   * A missing conductor wins over a tripped breaker.
   */
  public function testUnassignedWinsOverBreaker(): void {
    $ticket = $this->seedUnassignedTicket();
    $this->tripTheBreaker($ticket);
    self::assertSame('no conductor', $this->reasons->reasonFor($this->reloadTicket($ticket)));
  }

  /**
   * A ticket with an active run is not standing still at all.
   */
  public function testTicketWithActiveRunHasNoReason(): void {
    $ticket = $this->seedAssignedTicket('working');
    $this->claimService->claim($ticket, $this->conductor);
    self::assertSame('', $this->reasons->reasonFor($this->reloadTicket($ticket)));
  }

  /**
   * A deliberate freeze is reported even while a run is still finishing.
   *
   * The active-run short circuit sits BELOW the freeze check on purpose: the
   * operator's intent is the answer to "why will this stand still", and the run
   * itself is untouched (AC-5, asserted by ClaimFrozenTest).
   */
  public function testFrozenWinsOverAnActiveRun(): void {
    $ticket = $this->seedAssignedTicket('working');
    $this->claimService->claim($ticket, $this->conductor);
    $ticket = $this->reloadTicket($ticket);
    $ticket->setFrozen(TRUE)->save();
    self::assertSame('frozen', $this->reasons->reasonFor($ticket));
  }

  /**
   * A LAPSED claimed run does not hide the reason the ticket is standing still.
   */
  public function testLapsedClaimedRunDoesNotHideTheReason(): void {
    $blocker = $this->seedAssignedTicket('working', 'GL-STALL-LAPSED-BLOCKER');
    $ticket = $this->seedBlockedTicket($blocker);
    $expired = $this->container->get('datetime.time')->getRequestTime() - 90;
    $this->seedRun($ticket, 'working', 'claimed', $expired);
    self::assertSame('blocked', $this->reasons->reasonFor($this->reloadTicket($ticket)));
  }

  /**
   * A run whose lease still holds keeps the short circuit intact.
   */
  public function testUnexpiredRunStillShortCircuits(): void {
    $blocker = $this->seedAssignedTicket('working', 'GL-STALL-LIVE-BLOCKER');
    $ticket = $this->seedBlockedTicket($blocker);
    $this->seedRun($ticket, 'working', 'running');
    self::assertSame('', $this->reasons->reasonFor($this->reloadTicket($ticket)));
  }

  /**
   * A running run is live even when its lease has lapsed.
   */
  public function testRunningWithLapsedLeaseStillShortCircuits(): void {
    $blocker = $this->seedAssignedTicket('working', 'GL-STALL-RUNNING-LAPSED-BLOCKER');
    $ticket = $this->seedBlockedTicket($blocker);
    $expired = $this->container->get('datetime.time')->getRequestTime() - 90;
    $this->seedRun($ticket, 'working', 'running', $expired);
    self::assertSame('', $this->reasons->reasonFor($this->reloadTicket($ticket)));
  }

  /**
   * A finished ticket is not standing still, whatever else holds for it.
   */
  #[DataProvider('terminalStates')]
  public function testTerminalTicketHasNoReason(string $state): void {
    $ticket = $this->seedUnassignedTicket($state);
    $this->tripTheBreaker($ticket);
    $ticket = $this->reloadTicket($ticket);
    self::assertSame('', $this->reasons->reasonFor($ticket));
    $ticket->setFrozen(TRUE)->save();
    self::assertSame('', $this->reasons->reasonFor($ticket));
    // Saving closes a terminal ticket, which would hide the state check.
    \Drupal::database()->update('bb_ticket')
      ->fields(['closed' => 0])
      ->condition('id', $ticket->id())
      ->execute();
    $ticket = $this->reloadTicket($ticket);
    self::assertFalse($ticket->isClosed());
    self::assertSame('', $this->reasons->reasonFor($ticket), 'The terminal state alone settles it.');
  }

  /**
   * Terminal states of the unassigned-ticket workflow.
   *
   * @return array<string, array{string}>
   *   One case per terminal state.
   */
  public static function terminalStates(): array {
    return ['done' => ['done'], 'cancelled' => ['cancelled']];
  }

  /**
   * A closed ticket is not standing still, even in a claimable state.
   */
  public function testClosedTicketHasNoReason(): void {
    $ticket = $this->seedUnassignedTicket();
    $ticket->set('closed', TRUE)->save();
    self::assertSame('', $this->reasons->reasonFor($ticket));
  }

  /**
   * Creates a saved classified ticket with no conductor assigned.
   *
   * @param string $state
   *   The state to create it in.
   *
   * @return \Drupal\bb_core\Entity\BbTicketInterface
   *   The saved ticket.
   */
  private function seedUnassignedTicket(string $state = 'qualification'): BbTicketInterface {
    $identifier = 'GL-STALL-UNASSIGNED-' . mt_rand();
    $ticket = $this->container->get('entity_type.manager')->getStorage('bb_ticket')
      ->create([
        'identifier' => $identifier,
        'workflow' => 'bb_work',
        'state' => $state,
        'title' => $identifier,
        'project_id' => (int) $this->conductor->get('project_id')->target_id,
      ]);
    self::assertInstanceOf(BbTicketInterface::class, $ticket);
    $ticket->save();
    return $ticket;
  }

  /**
   * Creates a saved classified ticket with no workflow and no conductor.
   *
   * @return \Drupal\bb_core\Entity\BbTicketInterface
   *   The saved unclassified ticket.
   */
  private function seedUnclassifiedTicket(): BbTicketInterface {
    $identifier = 'GL-STALL-UNCLASSIFIED-' . mt_rand();
    $ticket = $this->container->get('entity_type.manager')->getStorage('bb_ticket')
      ->create([
        'identifier' => $identifier,
        'title' => $identifier,
        'project_id' => (int) $this->conductor->get('project_id')->target_id,
      ]);
    self::assertInstanceOf(BbTicketInterface::class, $ticket);
    $ticket->save();
    return $ticket;
  }

  /**
   * Points a ticket's blocked_by at an open blocker and saves it.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $blocker
   *   The blocking ticket; it is left in a non-terminal state, so it is open.
   * @param \Drupal\bb_core\Entity\BbTicketInterface|null $ticket
   *   The ticket to block; a fresh assigned ticket when omitted.
   *
   * @return \Drupal\bb_core\Entity\BbTicketInterface
   *   The saved blocked ticket.
   */
  private function seedBlockedTicket(BbTicketInterface $blocker, ?BbTicketInterface $ticket = NULL): BbTicketInterface {
    $ticket ??= $this->seedAssignedTicket('working');
    $ticket->set('blocked_by', [$blocker->id()]);
    $ticket->save();
    return $ticket;
  }

  /**
   * Normalizes a ticket as the JSON:API resource response does.
   */
  private function normalizeForJsonApi(BbTicketInterface $ticket): CacheableNormalization {
    $resource_type = $this->container->get('jsonapi.resource_type.repository')->get('bb_ticket', 'bb_ticket');
    self::assertInstanceOf(ResourceType::class, $resource_type);
    $normalization = $this->container->get('jsonapi.serializer')->normalize(
      ResourceObject::createFromEntity($resource_type, $ticket),
      'api_json',
      ['account' => $this->container->get('current_user')],
    );
    self::assertInstanceOf(CacheableNormalization::class, $normalization);
    return $normalization;
  }

  /**
   * Seeds recent failed runs that trip the failed-run circuit breaker.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket whose runs should trip the breaker.
   * @param int $failures
   *   How many failed runs to seed; three stop the ticket.
   */
  private function tripTheBreaker(BbTicketInterface $ticket, int $failures = 3): void {
    $changed = $this->container->get('datetime.time')->getRequestTime() - 30;
    for ($i = 0; $i < $failures; $i++) {
      $run = $this->seedRun($ticket, 'plan', 'failed');
      $this->container->get('database')->update('bb_run')
        ->fields(['changed' => $changed])
        ->condition('id', $run->id())
        ->execute();
    }
    // The runs were rewritten behind the storage; drop its stale copies.
    $this->container->get('entity_type.manager')->getStorage('bb_run')->resetCache();
  }

}
