<?php

declare(strict_types=1);

namespace Drupal\bb_core\Run;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityReferenceSelection\SelectionPluginManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Claim\FailedRunCircuitBreaker;
use Drupal\bb_core\Claim\TicketStallReason;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Routing\BbConductorRouteProvider;
use Drupal\bb_core\Routing\BbMachineRouteProvider;
use Drupal\state_machine\Plugin\Field\FieldType\StateItemInterface;

/**
 * Cancels, retries, re-dispatches and restarts runs.
 *
 * Every write reloads its targets, checks each for the acting account and
 * only then changes the first one: a refusal is an \InvalidArgumentException
 * and changes nothing. allowed() and the other questions are for rendering
 * and answer for the current user.
 *
 * A cancelled run leaves its ticket's state, labels and freeze alone and
 * counts neither as active nor towards the failed-run breaker, so the claim
 * logic gives the ticket one fresh run.
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 * @SuppressWarnings("PHPMD.TooManyMethods")
 */
final class RunInterventions {

  /**
   * Ends an open run.
   */
  public const string CANCEL = 'cancel';

  /**
   * Lifts the failed-run circuit breaker.
   */
  public const string RETRY = 'retry';

  /**
   * Moves the ticket to another conductor and retries.
   */
  public const string REDISPATCH = 'redispatch';

  /**
   * The run transition that cancels a failed run.
   */
  private const string CANCEL_FAILED = 'cancel_failed';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ActiveRuns $activeRuns,
    private readonly FailedRunCircuitBreaker $circuitBreaker,
    private readonly TicketRetry $ticketRetry,
    private readonly SelectionPluginManagerInterface $selectionManager,
    private readonly AccountInterface $currentUser,
  ) {
  }

  /**
   * Whether a run's row and page offer this action to the current user.
   *
   * For rendering only: the write checks again on the stored run.
   *
   * @param string $action
   *   One of the action constants.
   * @param \Drupal\bb_core\Entity\BbRunInterface $run
   *   The run.
   */
  public function allowed(string $action, BbRunInterface $run): bool {
    return match ($action) {
      self::CANCEL => $this->mayCancelOpenRun($run, $this->currentUser),
      self::RETRY => $this->mayRetry($run, $this->currentUser),
      self::REDISPATCH => $this->mayRedispatch($run, $this->currentUser),
      default => FALSE,
    };
  }

  /**
   * Cancels these open runs, or none, under the rule of Cancel run.
   *
   * @param array<int|string, \Drupal\bb_core\Entity\BbRunInterface> $runs
   *   The runs.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   The account cancelling them.
   * @param string $reason
   *   Why they end; each run's error log gets it with the account.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbRunInterface>
   *   The cancelled runs, keyed as given.
   *
   * @throws \InvalidArgumentException
   *   When one of them may not be cancelled; no run changed.
   */
  public function cancel(array $runs, AccountInterface $as, string $reason): array {
    $stored = $this->checked($runs, fn (BbRunInterface $run): bool => $this->mayCancelOpenRun($run, $as) && self::isValidCancelled($run));
    return $this->cancelAll($stored, $as, $reason);
  }

  /**
   * Cancels exactly these runs, or none, under the rule of a selection.
   *
   * Each is an open run the account may end, or a run Restart runs covers on
   * the account's machine or of a ticket it may edit.
   *
   * @param array<int|string, \Drupal\bb_core\Entity\BbRunInterface> $runs
   *   The runs.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   The account cancelling them.
   * @param string $reason
   *   Why they end.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbRunInterface>
   *   The cancelled runs, keyed as given.
   *
   * @throws \InvalidArgumentException
   *   When one of them may not be cancelled; no run changed.
   */
  public function cancelSelected(array $runs, AccountInterface $as, string $reason): array {
    return $this->cancelAll($this->checked($runs, fn (BbRunInterface $run): bool => $this->maySelect($run, $as)), $as, $reason);
  }

  /**
   * Cancels every open run of the ticket, or none.
   *
   * A parked ticket has no open run; its newest failed run is cancelled
   * instead, which restarts it.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   The account cancelling them.
   * @param string $reason
   *   Why they end.
   * @param string $name
   *   How the caller named the ticket, for a refusal.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbRunInterface>
   *   The cancelled runs.
   *
   * @throws \InvalidArgumentException
   *   When there is no such run or one may not be cancelled; no run changed.
   */
  public function cancelForTicket(BbTicketInterface $ticket, AccountInterface $as, string $reason, string $name): array {
    $runs = $this->activeRuns->openRuns($ticket) ?: array_filter([$this->parkedRun($ticket)]);
    if ($runs === []) {
      throw new \InvalidArgumentException(sprintf('Ticket %s has no active run and is not parked after repeated failed runs.', $name));
    }
    return $this->cancelAll($this->checked($runs, fn (BbRunInterface $run): bool => $this->mayCancel($run, $as), ' of ticket ' . $name), $as, $reason);
  }

  /**
   * Cancels the open runs on the account's machine that it may cancel.
   *
   * The others are skipped. An unknown machine, another owner's machine and a
   * machine without open runs all cancel nothing. Each affected ticket gets
   * one comment naming its runs.
   *
   * @param string $hostKey
   *   The machine's host key.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   The account cancelling them.
   * @param string $reason
   *   Why they end.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbRunInterface>
   *   The cancelled runs.
   *
   * @throws \InvalidArgumentException
   *   When the account may not comment; no run changed.
   */
  public function cancelOnMachine(string $hostKey, AccountInterface $as, string $reason): array {
    // Checked before the lookup, so the refusal reveals nothing about machines.
    if (!$this->entityTypeManager->getAccessControlHandler('bb_comment')->createAccess('bb_comment', $as)) {
      throw new \InvalidArgumentException('You may not comment on tickets.');
    }
    // A conductor acts as its owner, so it reaches only the owner's machines.
    $machines = $this->entityTypeManager->getStorage('bb_machine')->loadByProperties([
      'owner_user_id' => $as->id(),
      'host_key' => $hostKey,
    ]);
    $machine = reset($machines);
    $runs = $machine instanceof BbMachineInterface ? array_map($this->stored(...), $this->activeRuns->openOnMachine($machine)) : [];
    $runs = array_filter($runs, fn (?BbRunInterface $run): bool => $run !== NULL && $this->mayCancel($run, $as));
    // Validated before any run changes.
    $comments = $this->traceComments($runs, $as, $reason);
    $this->cancelAll($runs, $as, $reason);
    foreach ($comments as $comment) {
      $comment->save();
    }
    return $runs;
  }

  /**
   * Ends the ticket's open runs because the ticket itself changed.
   *
   * Asks no access: whoever may change the ticket ends its runs.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param string $note
   *   The line each run's error log gets.
   * @param int|null $exceptConductor
   *   A conductor whose runs go on.
   */
  public function endOpenRuns(BbTicketInterface $ticket, string $note, ?int $exceptConductor = NULL): void {
    foreach ($this->activeRuns->openRuns($ticket, $exceptConductor) as $run) {
      $this->end($run, $note);
    }
  }

  /**
   * Lets the ticket's conductor claim it once more after this failed run.
   *
   * @throws \InvalidArgumentException
   *   When the account may not retry the run; nothing changed.
   */
  public function retry(BbRunInterface $run, AccountInterface $as): void {
    $stored = $this->stored($run);
    $ticket = $stored?->getTicket();
    if ($stored === NULL || $ticket === NULL || !$this->mayRetry($stored, $as) || count($ticket->validate()) > 0) {
      throw new \InvalidArgumentException(sprintf('You may not retry run %s.', $run->uuid()));
    }
    $this->ticketRetry->request($ticket);
  }

  /**
   * Moves this failed run's ticket to another conductor, which claims it.
   *
   * The conductor must be one of redispatchTargets().
   *
   * @return \Drupal\bb_core\Entity\BbTicketInterface
   *   The moved ticket.
   *
   * @throws \InvalidArgumentException
   *   When the account may not move the ticket there; nothing changed.
   */
  public function redispatch(BbRunInterface $run, int $conductorId, AccountInterface $as): BbTicketInterface {
    $stored = $this->stored($run);
    $ticket = $stored?->getTicket();
    $moved = NULL;
    if ($stored !== NULL && $ticket !== NULL && $this->mayRedispatch($stored, $as) && isset($this->redispatchTargets($ticket)[$conductorId])) {
      // A copy, so a refused change stays out of the entity cache.
      $moved = (clone $ticket)->set('conductor_id', $conductorId);
    }
    if ($moved === NULL || count($moved->validate()) > 0) {
      throw new \InvalidArgumentException(sprintf('You may not re-dispatch run %s.', $run->uuid()));
    }
    $moved->save();
    $this->ticketRetry->request($moved);
    return $moved;
  }

  /**
   * Restarts these tickets: cancels each one's restart set as it is now.
   *
   * All or nothing; a closed or frozen ticket, or one with nothing to
   * restart, is left out.
   *
   * @param list<\Drupal\bb_core\Entity\BbTicketInterface> $tickets
   *   The tickets.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   The account restarting them.
   * @param string $reason
   *   Why their runs end.
   *
   * @return array<int, non-empty-array<int|string, \Drupal\bb_core\Entity\BbRunInterface>>
   *   The cancelled runs by ticket id; restarted tickets only.
   *
   * @throws \InvalidArgumentException
   *   When one run may not be cancelled; no run changed.
   */
  public function restart(array $tickets, AccountInterface $as, string $reason): array {
    $storage = $this->entityTypeManager->getStorage('bb_ticket');
    $runs = [];
    foreach ($tickets as $ticket) {
      $stored = $storage->loadUnchanged((int) $ticket->id());
      $runs += $stored instanceof BbTicketInterface ? $this->ticketRestartRuns($stored) : [];
    }
    return self::byTicket($this->cancelSelected($runs, $as, $reason));
  }

  /**
   * The conductors the ticket may move to, other than its own, by label.
   *
   * The ticket field's own picker: active conductors of the project whose
   * owner may take the work. Read for the current user.
   *
   * @return array<int, string>
   *   Conductor labels keyed by id.
   */
  public function redispatchTargets(BbTicketInterface $ticket): array {
    $handler = $this->selectionManager
      ->getSelectionHandler($ticket->get('conductor_id')->getFieldDefinition(), $ticket);
    $targets = [];
    foreach ($handler->getReferenceableEntities() as $labels) {
      foreach ($labels as $id => $label) {
        $targets[(int) $id] = Html::decodeEntities((string) $label);
      }
    }
    unset($targets[(int) $ticket->get('conductor_id')->target_id]);
    return $targets;
  }

  /**
   * The ticket's stall reason a failed run shows in place of Retry, or empty.
   *
   * Only the ticket's newest failed run speaks for the ticket; an older one,
   * or one the reader may retry, shows none.
   */
  public function retryStall(BbRunInterface $run): string {
    if ($run->getRunState() !== 'failed' || !$this->isNewestRun($run) || $this->mayRetry($run, $this->currentUser)) {
      return '';
    }
    return (string) $run->getTicket()?->get('stall_reason')->value;
  }

  /**
   * Cacheability of what a run says and offers on its row and its page.
   *
   * Retry, Re-dispatch and the stall follow the ticket, its newer runs, its
   * blockers, the project's conductors and their machines; a claim's words
   * change in time.
   */
  public static function runCacheability(BbRunInterface $run): CacheableMetadata {
    $ticket = $run->getTicket();
    $cache = $ticket instanceof BbTicketInterface
      ? TicketStallReason::cacheability($ticket)->addCacheTags(['bb_conductor_list', 'bb_machine_list'])
      : new CacheableMetadata();
    if ($run->getRunState() === 'claimed') {
      // "The claim lapses in …" turns into "The claim lapsed … ago".
      $cache->mergeCacheMaxAge(60);
    }
    return $cache;
  }

  /**
   * The run with this uuid as stored now, with its ticket, if it exists.
   */
  public function runByUuid(mixed $uuid): ?BbRunInterface {
    if (!is_string($uuid) || $uuid === '') {
      return NULL;
    }
    $runs = $this->entityTypeManager->getStorage('bb_run')->loadByProperties(['uuid' => $uuid]);
    $run = reset($runs);
    return $run instanceof BbRunInterface ? $this->stored($run) : NULL;
  }

  /**
   * The runs Restart runs covers on a machine or one conductor.
   *
   * Each ticket's own set (see ticketRestartRuns()), limited to the runs on
   * the target's conductors. Loaded without access checks; callers decide who
   * may restart.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbRunInterface>
   *   The covered runs keyed by id.
   */
  public function restartCoveredRuns(BbMachineInterface|BbConductorInterface $target): array {
    $storage = $this->entityTypeManager->getStorage('bb_run');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition($target instanceof BbMachineInterface ? 'conductor_id.entity.machine' : 'conductor_id', $target->id())
      ->condition('state', [...BbRunInterface::ACTIVE_STATES, 'failed'], 'IN')
      ->sort('id')
      ->execute();
    $runs = [];
    $sets = [];
    foreach ($storage->loadMultiple($ids) as $id => $run) {
      $ticket = $run instanceof BbRunInterface ? $run->getTicket() : NULL;
      if ($ticket === NULL) {
        continue;
      }
      $sets[$ticket->id()] ??= $this->ticketRestartRuns($ticket);
      if (isset($sets[$ticket->id()][$id])) {
        $runs[$id] = $run;
      }
    }
    return $runs;
  }

  /**
   * The runs restarting this ticket cancels.
   *
   * For an open ticket that is not frozen: its open runs, and
   * its newest run in the failed-run breaker's order when that one failed.
   * Loaded without access checks.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbRunInterface>
   *   The runs keyed by id.
   */
  public function ticketRestartRuns(BbTicketInterface $ticket): array {
    if ($ticket->isClosed() || $ticket->isFrozen()) {
      return [];
    }
    $runs = $this->activeRuns->openRuns($ticket);
    $newest = $this->newestByChange((int) $ticket->id());
    if ($newest?->getRunState() === 'failed') {
      $runs[$newest->id()] = $newest;
    }
    ksort($runs);
    return $runs;
  }

  /**
   * Whether the current user may restart this ticket now.
   *
   * The ticket has runs to restart, and the user may end each of them.
   */
  public function mayRestartTicket(BbTicketInterface $ticket): bool {
    $runs = $this->ticketRestartRuns($ticket);
    foreach ($runs as $run) {
      if (!$this->mayEnd($run, $this->currentUser)) {
        return FALSE;
      }
    }
    return $runs !== [];
  }

  /**
   * The runs grouped by ticket id, in the given order.
   *
   * @param array<int|string, \Drupal\bb_core\Entity\BbRunInterface> $runs
   *   The runs.
   *
   * @return array<int, non-empty-array<int|string, \Drupal\bb_core\Entity\BbRunInterface>>
   *   The runs keyed by run id, keyed by ticket id.
   */
  public static function byTicket(array $runs): array {
    $groups = [];
    foreach ($runs as $id => $run) {
      $groups[(int) $run->getTicketId()][$id] = $run;
    }
    return $groups;
  }

  /**
   * Whether the account owns the machine of the target.
   *
   * A conductor without a machine falls back to its own owner.
   */
  public static function mayRestartRuns(BbMachineInterface|BbConductorInterface $target, AccountInterface $account): bool {
    $machine = $target instanceof BbMachineInterface ? $target : $target->get('machine')->entity;
    // A referenced machine that no longer loads is no one's.
    if (!$machine instanceof BbMachineInterface && $target->get('machine')->target_id !== NULL) {
      return FALSE;
    }
    $owner = $machine instanceof BbMachineInterface ? $machine->get('owner_user_id')->target_id : $target->get('owner_user_id')->target_id;
    return $account->isAuthenticated() && (int) $owner === (int) $account->id();
  }

  /**
   * The reason Restart runs records, naming its level and target.
   */
  public static function restartReason(BbMachineInterface|BbConductorInterface|BbTicketInterface $target): string {
    return match (TRUE) {
      $target instanceof BbMachineInterface => sprintf('Restart runs (machine %s)', BbMachineRouteProvider::title($target)),
      $target instanceof BbConductorInterface => sprintf('Restart runs (runner %s)', BbConductorRouteProvider::title($target)),
      default => sprintf('Restart runs (ticket %s)', $target->getIdentifier() !== '' ? $target->getIdentifier() : (string) $target->label()),
    };
  }

  /**
   * The stored state of these runs, each one checked.
   *
   * @param array<int|string, \Drupal\bb_core\Entity\BbRunInterface> $runs
   *   The runs.
   * @param \Closure(\Drupal\bb_core\Entity\BbRunInterface): bool $allowed
   *   Whether the stored run may be cancelled.
   * @param string $where
   *   Follows the run's uuid in a refusal.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbRunInterface>
   *   The stored runs, keyed as given.
   *
   * @throws \InvalidArgumentException
   */
  private function checked(array $runs, \Closure $allowed, string $where = ''): array {
    $checked = [];
    foreach ($runs as $key => $run) {
      $stored = $this->stored($run);
      if ($stored === NULL || !$allowed($stored)) {
        throw new \InvalidArgumentException(sprintf('You may not cancel run %s%s.', $run->uuid(), $where));
      }
      $checked[$key] = $stored;
    }
    return $checked;
  }

  /**
   * The run as stored now, with its ticket as stored now.
   */
  private function stored(BbRunInterface $run): ?BbRunInterface {
    $stored = $this->entityTypeManager->getStorage('bb_run')->loadUnchanged((int) $run->id());
    if (!$stored instanceof BbRunInterface) {
      return NULL;
    }
    // Refreshes the static cache that getTicket() reads.
    $this->entityTypeManager->getStorage('bb_ticket')->loadUnchanged((int) $stored->getTicketId());
    return $stored;
  }

  /**
   * Whether the run stays valid once cancelled, tried on a copy.
   */
  private static function isValidCancelled(BbRunInterface $run): bool {
    $copy = clone $run;
    self::runState($copy)->applyTransitionById(self::cancelTransition($copy));
    return count($copy->validate()) === 0;
  }

  /**
   * Cancels checked runs; each error log says who and why.
   *
   * @param array<int|string, \Drupal\bb_core\Entity\BbRunInterface> $runs
   *   The runs.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   The account cancelling them.
   * @param string $reason
   *   Why they end.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbRunInterface>
   *   The same runs.
   */
  private function cancelAll(array $runs, AccountInterface $as, string $reason): array {
    foreach ($runs as $run) {
      $this->end($run, self::cancelNote($as, $reason));
    }
    return $runs;
  }

  /**
   * Cancels the run and appends the note to its error log.
   */
  private function end(BbRunInterface $run, string $note): void {
    self::runState($run)->applyTransitionById(self::cancelTransition($run));
    $log = rtrim($run->getErrorLog() ?? '', "\r\n");
    $run->setErrorLog($log === '' ? $note : $log . "\n" . $note);
    $run->save();
  }

  /**
   * The error-log line of a cancel: who and why.
   */
  private static function cancelNote(AccountInterface $as, string $reason): string {
    return sprintf('cancelled by %s: %s', $as->getAccountName(), $reason);
  }

  /**
   * One validated, unsaved trace comment per ticket of these runs.
   *
   * @param array<int|string, \Drupal\bb_core\Entity\BbRunInterface> $runs
   *   The runs about to be cancelled.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   The account cancelling them, the comments' author.
   * @param string $reason
   *   Why they end.
   *
   * @return list<\Drupal\Core\Entity\ContentEntityInterface>
   *   The comments.
   *
   * @throws \InvalidArgumentException
   */
  private function traceComments(array $runs, AccountInterface $as, string $reason): array {
    $comments = [];
    foreach (self::byTicket($runs) as $ticket_id => $group) {
      $lines = array_map(static fn (BbRunInterface $run): string => sprintf('Run %s %s', $run->uuid(), self::cancelNote($as, $reason)), $group);
      $comment = $this->entityTypeManager->getStorage('bb_comment')->create([
        'ticket_id' => $ticket_id,
        'author' => $as->id(),
        'type' => 'comment',
        'body' => ['value' => implode("\n\n", $lines), 'format' => 'bb_rich'],
      ]);
      assert($comment instanceof ContentEntityInterface);
      foreach ($comment->validate() as $violation) {
        throw new \InvalidArgumentException(sprintf('%s: %s', $violation->getPropertyPath(), strip_tags((string) $violation->getMessage())));
      }
      $comments[] = $comment;
    }
    return $comments;
  }

  /**
   * Whether the account may cancel this run while it is open.
   *
   * A parked ticket's failed run is restarted through Restart runs instead.
   */
  private function mayCancelOpenRun(BbRunInterface $run, AccountInterface $as): bool {
    return in_array($run->getRunState(), BbRunInterface::ACTIVE_STATES, TRUE) && $this->mayEnd($run, $as);
  }

  /**
   * Whether the account may cancel this open run or its ticket's parked run.
   */
  private function mayCancel(BbRunInterface $run, AccountInterface $as): bool {
    $ticket = $run->getTicket();
    return $ticket !== NULL
      && (in_array($run->getRunState(), BbRunInterface::ACTIVE_STATES, TRUE) || $this->parkedRun($ticket)?->id() === $run->id())
      && $this->mayEnd($run, $as);
  }

  /**
   * Whether the account may end this run by its state.
   */
  private function mayEnd(BbRunInterface $run, AccountInterface $as): bool {
    $ticket = $run->getTicket();
    return $ticket !== NULL
      && $ticket->access('update', $as)
      && $run->access('view', $as)
      && $run->access('update', $as)
      && $run->get('state')->access('edit', $as)
      && self::runState($run)->isTransitionAllowed(self::cancelTransition($run));
  }

  /**
   * Whether the account may cancel this run as part of a selection.
   */
  private function maySelect(BbRunInterface $run, AccountInterface $as): bool {
    $ticket = $run->getTicket();
    if ($ticket === NULL) {
      return FALSE;
    }
    $restartable = isset($this->ticketRestartRuns($ticket)[$run->id()]);
    $conductor = $run->get('conductor_id')->entity;
    if ($restartable && $conductor instanceof BbConductorInterface && self::mayRestartRuns($conductor, $as)) {
      return self::runState($run)->isTransitionAllowed(self::cancelTransition($run));
    }
    return ($restartable || in_array($run->getRunState(), BbRunInterface::ACTIVE_STATES, TRUE)) && $this->mayEnd($run, $as);
  }

  /**
   * Whether the account may retry this failed run now.
   *
   * Offered on the ticket's newest run while a conductor can claim again: a
   * frozen, blocked, closed or unassigned ticket would not change.
   */
  private function mayRetry(BbRunInterface $run, AccountInterface $as): bool {
    $ticket = $run->getTicket();
    return $ticket !== NULL
      && $run->getRunState() === 'failed'
      && $ticket->access('update', $as)
      && $run->access('view', $as)
      && $ticket->getConductor() !== NULL
      && !$ticket->isFrozen()
      && !$ticket->isClosed()
      && !$ticket->hasOpenBlockers()
      && $this->isNewestRun($run);
  }

  /**
   * Whether the account may re-dispatch this failed run's ticket now.
   */
  private function mayRedispatch(BbRunInterface $run, AccountInterface $as): bool {
    $ticket = $run->getTicket();
    return $ticket !== NULL
      && $this->mayRetry($run, $as)
      && $ticket->get('conductor_id')->access('edit', $as)
      && $this->redispatchTargets($ticket) !== [];
  }

  /**
   * The newest failed run of a ticket the failed-run breaker holds, if any.
   *
   * Held means waiting for its next attempt or parked. Cancelling the run
   * restarts the ticket: a non-failed newest run ends the failure streak.
   * Loaded without access checks.
   */
  private function parkedRun(BbTicketInterface $ticket): ?BbRunInterface {
    if (!$this->circuitBreaker->isTripped($ticket)) {
      return NULL;
    }
    return $this->newestByChange((int) $ticket->id());
  }

  /**
   * Whether no run of the ticket is newer than this one.
   *
   * Newer in the ticket's Run history order (`RunsItemList`), so the run that
   * offers Retry is the top row.
   */
  private function isNewestRun(BbRunInterface $run): bool {
    $newest = $this->entityTypeManager->getStorage('bb_run')->getQuery()
      ->accessCheck(FALSE)
      ->condition('ticket_id', $run->getTicketId())
      ->sort('created', 'DESC')
      ->sort('id', 'DESC')
      ->range(0, 1)
      ->execute();
    return (int) reset($newest) === (int) $run->id();
  }

  /**
   * The ticket's newest run in the failed-run breaker's order, if any.
   */
  private function newestByChange(int $ticket_id): ?BbRunInterface {
    $storage = $this->entityTypeManager->getStorage('bb_run');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('ticket_id', $ticket_id)
      ->sort('changed', 'DESC')
      ->sort('id', 'DESC')
      ->range(0, 1)
      ->execute();
    $run = $ids ? $storage->load(reset($ids)) : NULL;
    return $run instanceof BbRunInterface ? $run : NULL;
  }

  /**
   * The transition that cancels this run: `cancel_failed` for a failed run.
   */
  private static function cancelTransition(BbRunInterface $run): string {
    return $run->getRunState() === 'failed' ? self::CANCEL_FAILED : self::CANCEL;
  }

  /**
   * The run's workflow state item.
   */
  private static function runState(BbRunInterface $run): StateItemInterface {
    $item = $run->get('state')->first();
    assert($item instanceof StateItemInterface);
    return $item;
  }

}
