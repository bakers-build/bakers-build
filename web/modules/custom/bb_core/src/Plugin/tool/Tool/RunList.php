<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Entity\TicketRun;
use Drupal\bb_core\Run\RunInterventions;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists a readable ticket's viewable runs, newest first, without their logs.
 *
 * With restartable: the runs Restart runs would cancel on a ticket, machine or
 * conductor, grouped by ticket.
 */
#[Tool(
  id: 'bakers_run_list',
  label: new TranslatableMarkup('List ticket runs'),
  description: new TranslatableMarkup('Lists the runs of a ticket you can view, newest first: state, the ticket state the run started in, agent, conductor, start time, whether the run is closed, run number and ticket. With restartable: only the runs Restart runs would cancel, all on one page and grouped by ticket: each open, unfrozen ticket’s claimed or running runs and its newest run when that failed. Then machine_id or conductor list the runs on your machine or your machine’s conductor (another owner’s look empty); a ticket lists its runs when you may restart it. Cancel the chosen ones with bakers_run_cancel runs. With from and to instead: your own runs that started (or, unstarted, were created) before to and closed at or after from or are still open, oldest first, up to 1000 per page; a ticket or project you cannot read is left out of its row and sets omitted.'),
  operation: ToolOperation::Read,
  permission: 'view bb_run',
  input_definitions: [
    'ticket' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Ticket'),
      description: new TranslatableMarkup('Ticket identifier (e.g. BAKERS-15) or UUID. Give exactly one of ticket, machine_id or conductor.'),
      required: FALSE,
    ),
    'machine_id' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Machine ID'),
      description: new TranslatableMarkup('The machine_id of one of your machines; needs restartable.'),
      required: FALSE,
    ),
    'conductor' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Conductor'),
      description: new TranslatableMarkup('Conductor UUID; needs restartable.'),
      required: FALSE,
    ),
    'restartable' => new InputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Restartable'),
      description: new TranslatableMarkup('List only the runs Restart runs would cancel, without paging.'),
      required: FALSE,
    ),
    'from' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('From'),
      description: new TranslatableMarkup('Window start, an ISO 8601 instant with offset; give it with to instead of ticket, machine_id or conductor. The window spans at most 400 days.'),
      required: FALSE,
    ),
    'to' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('To'),
      description: new TranslatableMarkup('Window end (exclusive), an ISO 8601 instant with offset.'),
      required: FALSE,
    ),
    'limit' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Limit'),
      description: new TranslatableMarkup('Rows per page, 1-100 (1-1000 with from and to); default 50.'),
      required: FALSE,
    ),
    'offset' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Offset'),
      description: new TranslatableMarkup('Rows to skip; default 0.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'runs' => new ListOutputDefinition(
      label: new TranslatableMarkup('Runs'),
      description: new TranslatableMarkup('The viewable runs, or with restartable the restartable runs.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Run'),
        description: new TranslatableMarkup('One run.'),
        property_definitions: [
          'uuid' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('UUID'),
            description: new TranslatableMarkup('The run UUID.'),
          ),
          'state' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('State'),
            description: new TranslatableMarkup('The run state, e.g. running or done.'),
          ),
          'state_at_start' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('State at start'),
            description: new TranslatableMarkup('The ticket state the run started in.'),
            nullable: TRUE,
          ),
          'agent' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Agent'),
            description: new TranslatableMarkup('The agent that ran.'),
            nullable: TRUE,
          ),
          'conductor' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Conductor'),
            description: new TranslatableMarkup('The conductor UUID.'),
            nullable: TRUE,
          ),
          'started_at' => new OutputDefinition(
            data_type: 'integer',
            label: new TranslatableMarkup('Started at'),
            description: new TranslatableMarkup('Unix time the run started.'),
            nullable: TRUE,
          ),
          'closed' => new OutputDefinition(
            data_type: 'boolean',
            label: new TranslatableMarkup('Closed'),
            description: new TranslatableMarkup('Whether the run is fully wound up.'),
          ),
          'number' => new OutputDefinition(
            data_type: 'integer',
            label: new TranslatableMarkup('Number'),
            description: new TranslatableMarkup('The run number.'),
          ),
          'ticket' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Ticket'),
            description: new TranslatableMarkup('The ticket identifier.'),
          ),
          'ticket_title' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Ticket title'),
            description: new TranslatableMarkup('The ticket title.'),
          ),
          'closed_date' => new OutputDefinition(
            data_type: 'integer',
            label: new TranslatableMarkup('Closed date'),
            description: new TranslatableMarkup('Unix time the run was closed, or null while open.'),
            nullable: TRUE,
          ),
          'ticket_uuid' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Ticket UUID'),
            description: new TranslatableMarkup('The ticket UUID, or null.'),
            nullable: TRUE,
          ),
          'project' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Project'),
            description: new TranslatableMarkup('The ticket’s project UUID, or null when unreadable.'),
            nullable: TRUE,
          ),
          'project_name' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Project name'),
            description: new TranslatableMarkup('The project name, or null when unreadable.'),
            nullable: TRUE,
          ),
        ],
      ),
    ),
    'next_offset' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Next offset'),
      description: new TranslatableMarkup('The offset of the next page, or null on the last page and with restartable.'),
      nullable: TRUE,
    ),
    'omitted' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Omitted'),
      description: new TranslatableMarkup('TRUE when a row left out a ticket or project the caller cannot read.'),
    ),
  ],
)]
final class RunList extends ToolBase {

  use TicketInputTrait;
  use PagedQueryTrait;

  /**
   * Reads the run columns of a time window.
   */
  protected Connection $database;

  /**
   * Says which runs a restart covers.
   */
  protected RunInterventions $interventions;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    // ToolBase's constructor is final, so the service is set here.
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->database = $container->get('database');
    $instance->interventions = $container->get('bb_core.run_interventions');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    if (isset($values['from']) || isset($values['to'])) {
      if (array_filter(array_intersect_key($values, array_flip(['ticket', 'machine_id', 'conductor', 'restartable'])))) {
        throw new \InvalidArgumentException('Give from and to without ticket, machine_id, conductor or restartable.');
      }
      return $this->windowRuns($values);
    }
    $ticket_input = (string) ($values['ticket'] ?? '');
    $machine = (string) ($values['machine_id'] ?? '');
    $conductor = (string) ($values['conductor'] ?? '');
    if (count(array_filter([$ticket_input, $machine, $conductor], static fn (string $value): bool => $value !== '')) !== 1) {
      throw new \InvalidArgumentException('Give exactly one of ticket, machine_id or conductor.');
    }
    if (empty($values['restartable'])) {
      if ($ticket_input === '') {
        throw new \InvalidArgumentException('machine_id and conductor list restartable runs only; set restartable.');
      }
      return $this->ticketRuns($ticket_input, $values);
    }
    $runs = match (TRUE) {
      $machine !== '' => $this->machineRuns($machine),
      $conductor !== '' => $this->conductorRuns($conductor),
      default => $this->restartableTicketRuns($ticket_input),
    };
    $rows = [];
    foreach (RunInterventions::byTicket($runs) as $group) {
      foreach ($group as $run) {
        $rows[] = $this->row($run);
      }
    }
    return ExecutableResult::success(new TranslatableMarkup('@count runs found.', ['@count' => count($rows)]), [
      'runs' => $rows,
      'next_offset' => NULL,
      'omitted' => FALSE,
    ]);
  }

  /**
   * One page of the ticket's viewable runs, newest first.
   *
   * @param string $input
   *   The ticket identifier or UUID.
   * @param array<string, mixed> $values
   *   The tool input, for paging.
   */
  private function ticketRuns(string $input, array $values): ExecutableResult {
    $ticket = $this->readableTicket($input);
    $storage = $this->entities()->getStorage('bb_run');
    $query = $storage->getQuery()->accessCheck(TRUE)->condition('ticket_id', $ticket->id())->sort('id', 'DESC');
    [$ids, $next] = $this->page($query, $values);
    $runs = [];
    foreach ($storage->loadMultiple($ids) as $run) {
      assert($run instanceof TicketRun);
      if ($run->access('view', $this->currentUser)) {
        $runs[] = $this->row($run);
      }
    }
    return ExecutableResult::success(new TranslatableMarkup('@count runs found.', ['@count' => count($runs)]), [
      'runs' => $runs,
      'next_offset' => $next,
      'omitted' => FALSE,
    ]);
  }

  /**
   * The output row of a run.
   *
   * @return array<string, mixed>
   *   The row.
   */
  private function row(TicketRun $run): array {
    $started = $run->get('started_at')->value;
    $closed_date = $run->get('closed_date')->value;
    $ticket = $run->getTicket();
    $project = $ticket?->get('project_id')->entity;
    $project = $project?->access('view', $this->currentUser) ? $project : NULL;
    return [
      'uuid' => $run->uuid(),
      'state' => (string) $run->get('state')->value,
      'state_at_start' => $run->get('state_at_start')->value,
      'agent' => $run->get('agent')->value,
      'conductor' => $run->get('conductor_id')->entity?->uuid(),
      'started_at' => $started === NULL ? NULL : (int) $started,
      'closed' => (bool) $run->get('closed')->value,
      'number' => (int) $run->id(),
      'ticket' => (string) $ticket?->getIdentifier(),
      'ticket_title' => (string) $ticket?->getTitle(),
      'closed_date' => $closed_date === NULL ? NULL : (int) $closed_date,
      'ticket_uuid' => $ticket?->uuid(),
      'project' => $project?->uuid(),
      'project_name' => $project?->label(),
    ];
  }

  /**
   * One page of the caller's own runs overlapping a time window, oldest first.
   *
   * @param array<string, mixed> $values
   *   The tool input: from, to and paging.
   *
   * @throws \InvalidArgumentException
   */
  private function windowRuns(array $values): ExecutableResult {
    $from = self::instant($values['from'] ?? NULL);
    $to = self::instant($values['to'] ?? NULL);
    if ($to <= $from || $to - $from > 400 * 86400) {
      throw new \InvalidArgumentException('Select a window of at most 400 days, from before to.');
    }
    // There is deliberately no owner selector.
    $query = $this->entities()->getStorage('bb_run')->getQuery()->accessCheck(TRUE)
      ->condition('owner_user_id', $this->currentUser->id())
      ->condition('type', 'ticket');
    $query->condition($query->orConditionGroup()
      ->condition('started_at', $to, '<')
      ->condition($query->andConditionGroup()->notExists('started_at')->condition('created', $to, '<')));
    $query->condition($query->orConditionGroup()
      ->condition('closed_date', $from, '>=')
      ->notExists('closed_date'));
    [$ids, $next] = $this->page($query->sort('id'), $values, 1000);
    // Columns, not entities: loading a long history of full runs (logs
    // included) is the cost this mode exists to avoid. The ids passed the
    // entity query's access check; the caller owns every one of them.
    $columns = $ids === [] ? [] : $this->database->select('bb_run', 'r')
      ->fields('r', [
        'id', 'uuid', 'state', 'state_at_start', 'agent', 'conductor_id',
        'started_at', 'closed', 'closed_date', 'ticket_id',
      ])
      ->condition('id', $ids, 'IN')
      ->orderBy('id')
      ->execute()
      ->fetchAll(FetchAs::Associative);
    $tickets = $this->readable('bb_ticket', array_column($columns, 'ticket_id'));
    $projects = $this->readable('bb_project', array_map(static fn (EntityInterface $ticket) => $ticket->get('project_id')->target_id, $tickets));
    $conductors = array_filter(array_column($columns, 'conductor_id'));
    $conductors = $conductors === [] ? [] : $this->entities()->getStorage('bb_conductor')->loadMultiple(array_unique($conductors));
    $omitted = FALSE;
    $rows = [];
    foreach ($columns as $run) {
      $ticket = $tickets[$run['ticket_id'] ?? ''] ?? NULL;
      $ticket = $ticket instanceof BbTicketInterface ? $ticket : NULL;
      $project_id = $ticket?->get('project_id')->target_id;
      $project = $projects[$project_id ?? ''] ?? NULL;
      $omitted = $omitted || $ticket === NULL || ($project === NULL && $project_id !== NULL);
      $rows[] = $this->windowRow($run, $ticket, $project, $conductors[$run['conductor_id'] ?? ''] ?? NULL);
    }
    return ExecutableResult::success(new TranslatableMarkup('@count runs found.', ['@count' => count($rows)]), [
      'runs' => $rows,
      'next_offset' => $next,
      'omitted' => $omitted,
    ]);
  }

  /**
   * The output row of a run read as columns, in the shape of row().
   *
   * @param array<string, mixed> $run
   *   The run's columns.
   * @param \Drupal\bb_core\Entity\BbTicketInterface|null $ticket
   *   Its ticket, when readable.
   * @param \Drupal\Core\Entity\EntityInterface|null $project
   *   The ticket's project, when readable.
   * @param \Drupal\Core\Entity\EntityInterface|null $conductor
   *   Its conductor.
   *
   * @return array<string, mixed>
   *   The row.
   */
  private function windowRow(array $run, ?BbTicketInterface $ticket, ?EntityInterface $project, ?EntityInterface $conductor): array {
    $unix = static fn (mixed $value): ?int => $value === NULL ? NULL : (int) $value;
    return [
      'uuid' => $run['uuid'],
      'state' => (string) $run['state'],
      'state_at_start' => $run['state_at_start'],
      'agent' => $run['agent'],
      'conductor' => $conductor?->uuid(),
      'started_at' => $unix($run['started_at']),
      'closed' => (bool) $run['closed'],
      'number' => (int) $run['id'],
      'ticket' => (string) $ticket?->getIdentifier(),
      'ticket_title' => (string) $ticket?->getTitle(),
      'closed_date' => $unix($run['closed_date']),
      'ticket_uuid' => $ticket?->uuid(),
      'project' => $project?->uuid(),
      'project_name' => $project?->label(),
    ];
  }

  /**
   * Loads the entities of the given ids the caller may view.
   *
   * @param string $type
   *   The entity type.
   * @param array<int|string|null> $ids
   *   Ids; NULL entries are skipped.
   *
   * @return array<int|string, \Drupal\Core\Entity\ContentEntityInterface>
   *   Readable entities keyed by id.
   */
  private function readable(string $type, array $ids): array {
    $ids = array_unique(array_filter($ids, static fn ($id) => $id !== NULL));
    if ($ids === []) {
      return [];
    }
    /** @var array<int|string, \Drupal\Core\Entity\ContentEntityInterface> $entities */
    $entities = $this->entities()->getStorage($type)->loadMultiple($ids);
    return array_filter($entities, fn (EntityInterface $entity) => $entity->access('view', $this->currentUser));
  }

  /**
   * Parses an ISO 8601 instant with offset to a timestamp.
   *
   * @throws \InvalidArgumentException
   */
  private static function instant(mixed $value): int {
    $pattern = '/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/';
    if (!is_string($value) || !preg_match($pattern, $value, $match)) {
      throw new \InvalidArgumentException('From and to are ISO 8601 instants with offset.');
    }
    $time = new \DateTimeImmutable($value);
    // PHP rolls invalid fields over (February 30 becomes March 2); refuse them.
    if ($time->format('Y-m-d\TH:i:s') !== $match[1]) {
      throw new \InvalidArgumentException('From and to are ISO 8601 instants with offset.');
    }
    return $time->getTimestamp();
  }

  /**
   * The restartable runs of the caller's machine with this machine_id.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\TicketRun>
   *   The runs keyed by id.
   */
  private function machineRuns(string $host_key): array {
    $storage = $this->entities()->getStorage('bb_machine');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('owner_user_id', $this->currentUser->id())
      ->condition('host_key', $host_key)
      ->range(0, 1)
      ->execute();
    $machine = $ids ? $storage->load(reset($ids)) : NULL;
    return $machine instanceof BbMachineInterface ? $this->interventions->restartCoveredRuns($machine) : [];
  }

  /**
   * The restartable runs of this conductor, when it is on the caller's machine.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\TicketRun>
   *   The runs keyed by id.
   */
  private function conductorRuns(string $uuid): array {
    $conductors = $this->entities()->getStorage('bb_conductor')->loadByProperties(['uuid' => $uuid]);
    $conductor = reset($conductors);
    return $conductor instanceof BbConductorInterface && RunInterventions::mayRestartRuns($conductor, $this->currentUser)
      ? $this->interventions->restartCoveredRuns($conductor)
      : [];
  }

  /**
   * The ticket's restart runs, when the caller may restart it.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\TicketRun>
   *   The runs keyed by id.
   */
  private function restartableTicketRuns(string $input): array {
    $ticket = $this->readableTicket($input);
    return $this->interventions->mayRestartTicket($ticket) ? $this->interventions->ticketRestartRuns($ticket) : [];
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // Ticket, machine and conductor access, checked in doExecute(), decide.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
