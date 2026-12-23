<?php

declare(strict_types=1);

namespace Drupal\bb_core\Run;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * Says which runs are active, and which can still be ended.
 *
 * A running run is always active: nothing renews its lease. A claimed run is
 * active until its lease ends, and without a lease (0 or NULL) for good.
 * Open runs also hold the claims whose lease is over: they no longer count,
 * but a freeze, a cancel or a state change still ends them.
 *
 * Runs are loaded without access checks; callers decide who may see or end
 * them.
 */
final class ActiveRuns {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TimeInterface $time,
  ) {
  }

  /**
   * Narrows a run query to active runs.
   *
   * @param T $query
   *   A bb_run entity or aggregate query.
   *
   * @return T
   *   The same query.
   *
   * @template T of \Drupal\Core\Entity\Query\QueryInterface
   */
  public function narrow(QueryInterface $query): QueryInterface {
    return $query->condition($query->orConditionGroup()
      ->condition('state', 'running')
      ->condition($query->andConditionGroup()
        ->condition('state', 'claimed')
        ->condition($query->orConditionGroup()
          ->notExists('claim_expires_at')
          ->condition('claim_expires_at', 0)
          ->condition('claim_expires_at', $this->time->getRequestTime(), '>='))));
  }

  /**
   * Whether this loaded run is active: the rule of narrow().
   */
  public function isActive(BbRunInterface $run): bool {
    $expires = (int) $run->getClaimExpiresAt();
    return match ($run->getRunState()) {
      'running' => TRUE,
      'claimed' => $expires === 0 || $expires >= $this->time->getRequestTime(),
      default => FALSE,
    };
  }

  /**
   * The active runs of these tickets.
   *
   * @param array<int|string> $ticketIds
   *   Ticket entity ids.
   *
   * @return array<int, non-empty-array<int|string, \Drupal\bb_core\Entity\BbRunInterface>>
   *   The runs keyed by run id, keyed by ticket id.
   */
  public function forTickets(array $ticketIds): array {
    $groups = [];
    foreach ($ticketIds === [] ? [] : $this->load($this->narrow($this->query()->condition('ticket_id', $ticketIds, 'IN'))) as $id => $run) {
      $groups[(int) $run->getTicketId()][$id] = $run;
    }
    return $groups;
  }

  /**
   * Whether the ticket has an active run.
   */
  public function has(BbTicketInterface $ticket): bool {
    return !$ticket->isNew()
      && $this->narrow($this->query()->condition('ticket_id', $ticket->id()))->range(0, 1)->execute() !== [];
  }

  /**
   * The active runs of the machine's conductors, across projects.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbRunInterface>
   *   The runs keyed by id.
   */
  public function onMachine(BbMachineInterface $machine): array {
    return $this->load($this->narrow($this->query()->condition('conductor_id.entity.machine', $machine->id())));
  }

  /**
   * The ticket's open runs, optionally off one conductor.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbRunInterface>
   *   The runs keyed by id.
   */
  public function openRuns(BbTicketInterface $ticket, ?int $exceptConductor = NULL): array {
    $query = $this->open()->condition('ticket_id', $ticket->id());
    if ($exceptConductor !== NULL) {
      $query->condition('conductor_id', $exceptConductor, '<>');
    }
    return $this->load($query);
  }

  /**
   * The open runs of the machine's conductors, across projects.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbRunInterface>
   *   The runs keyed by id.
   */
  public function openOnMachine(BbMachineInterface $machine): array {
    return $this->load($this->open()->condition('conductor_id.entity.machine', $machine->id()));
  }

  /**
   * A query over all runs.
   */
  private function query(): QueryInterface {
    return $this->entityTypeManager->getStorage('bb_run')->getQuery()->accessCheck(FALSE);
  }

  /**
   * A query over open runs.
   */
  private function open(): QueryInterface {
    return $this->query()->condition('state', BbRunInterface::ACTIVE_STATES, 'IN');
  }

  /**
   * Loads the runs a query finds, oldest first.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbRunInterface>
   *   The runs keyed by id.
   */
  private function load(QueryInterface $query): array {
    $ids = $query->sort('id')->execute();
    assert(is_array($ids));
    /** @var array<int|string, \Drupal\bb_core\Entity\BbRunInterface> $runs */
    $runs = $this->entityTypeManager->getStorage('bb_run')->loadMultiple($ids);
    return $runs;
  }

}
