<?php

declare(strict_types=1);

namespace Drupal\bb_track\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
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
 * Reads one page of the caller's own runs that overlap a time window.
 */
#[Tool(
  id: 'bakers_track_run_list',
  label: new TranslatableMarkup('List own runs of a time window'),
  description: new TranslatableMarkup("Returns the caller’s own runs that started (or, unstarted, were created) before to and closed at or after from or are still open, with the readable tickets and projects they reference. The window spans at most 400 days. A reference the caller cannot read is null and sets omitted."),
  operation: ToolOperation::Read,
  input_definitions: [
    'from' => new InputDefinition('string', new TranslatableMarkup('From'), new TranslatableMarkup('Window start, an ISO 8601 instant with offset.')),
    'to' => new InputDefinition('string', new TranslatableMarkup('To'), new TranslatableMarkup('Window end (exclusive), an ISO 8601 instant with offset.')),
    'limit' => new InputDefinition('integer', new TranslatableMarkup('Limit'), new TranslatableMarkup('Rows per page, 1 to 1000.'), required: FALSE, default_value: 500),
    'offset' => new InputDefinition('integer', new TranslatableMarkup('Offset'), new TranslatableMarkup('Rows to skip; use next_offset of the previous page.'), required: FALSE, default_value: 0),
  ],
  output_definitions: [
    'data' => new ListOutputDefinition(
      label: new TranslatableMarkup('Runs'),
      description: new TranslatableMarkup('The page, oldest first by id.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Run'),
        description: new TranslatableMarkup('One run.'),
        property_definitions: [
          'id' => new OutputDefinition('string', new TranslatableMarkup('UUID'), new TranslatableMarkup('Run UUID.')),
          'started_at' => new OutputDefinition('integer', new TranslatableMarkup('Started at'), new TranslatableMarkup('Unix time the run started, or null.'), nullable: TRUE),
          'closed_date' => new OutputDefinition('integer', new TranslatableMarkup('Closed date'), new TranslatableMarkup('Unix time the run closed, or null while open.'), nullable: TRUE),
          'state' => new OutputDefinition('string', new TranslatableMarkup('State'), new TranslatableMarkup('claimed, running, done, …')),
          'state_at_start' => new OutputDefinition('string', new TranslatableMarkup('Ticket state at start'), new TranslatableMarkup('The ticket state the run started in, or null.'), nullable: TRUE),
          'ticket_id' => new OutputDefinition('string', new TranslatableMarkup('Ticket'), new TranslatableMarkup('Ticket UUID, or null.'), nullable: TRUE),
          'conductor_id' => new OutputDefinition('string', new TranslatableMarkup('Conductor'), new TranslatableMarkup('Conductor UUID, or null.'), nullable: TRUE),
        ],
      ),
    ),
    'projects' => new ListOutputDefinition(
      label: new TranslatableMarkup('Projects'),
      description: new TranslatableMarkup('Readable projects of the referenced tickets.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Project'),
        description: new TranslatableMarkup('One project.'),
        property_definitions: [
          'id' => new OutputDefinition('string', new TranslatableMarkup('UUID'), new TranslatableMarkup('Project UUID.')),
          'name' => new OutputDefinition('string', new TranslatableMarkup('Name'), new TranslatableMarkup('Project name.')),
        ],
      ),
    ),
    'tickets' => new ListOutputDefinition(
      label: new TranslatableMarkup('Tickets'),
      description: new TranslatableMarkup('Readable referenced tickets.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Ticket'),
        description: new TranslatableMarkup('One ticket.'),
        property_definitions: [
          'id' => new OutputDefinition('string', new TranslatableMarkup('UUID'), new TranslatableMarkup('Ticket UUID.')),
          'identifier' => new OutputDefinition('string', new TranslatableMarkup('Identifier'), new TranslatableMarkup('Ticket identifier.')),
          'title' => new OutputDefinition('string', new TranslatableMarkup('Title'), new TranslatableMarkup('Ticket title.')),
          'project_id' => new OutputDefinition('string', new TranslatableMarkup('Project'), new TranslatableMarkup('Project UUID, or null.'), nullable: TRUE),
        ],
      ),
    ),
    'omitted' => new OutputDefinition('boolean', new TranslatableMarkup('Omitted'), new TranslatableMarkup('TRUE when a referenced ticket, project or conductor is unreadable.')),
    'next_offset' => new OutputDefinition('integer', new TranslatableMarkup('Next offset'), new TranslatableMarkup('Offset of the next page, or null on the last page.'), nullable: TRUE),
  ],
)]
final class TrackRunList extends ToolBase {

  /**
   * Queries runs and loads their references.
   */
  protected EntityTypeManagerInterface $entities;

  /**
   * Reads the run columns.
   */
  protected Connection $database;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    // ToolBase's constructor is final, so the services are set here.
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entities = $container->get('entity_type.manager');
    $instance->database = $container->get('database');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    [$from, $to, $limit, $offset] = $this->selection($values);
    // There is deliberately no owner selector.
    $query = $this->entities->getStorage('bb_run')->getQuery()->accessCheck(TRUE)
      ->condition('owner_user_id', $this->currentUser->id());
    $query->condition($query->orConditionGroup()
      ->condition('started_at', $to, '<')
      ->condition($query->andConditionGroup()->notExists('started_at')->condition('created', $to, '<')));
    $query->condition($query->orConditionGroup()
      ->condition('closed_date', $from, '>=')
      ->notExists('closed_date'));
    $ids = array_values($query->sort('id')->range($offset, $limit + 1)->execute());
    $more = count($ids) > $limit;
    $ids = array_slice($ids, 0, $limit);
    // Columns, not entities: loading full runs (logs included) is the cost
    // this tool exists to avoid. The ids are already access-checked.
    $runs = $ids === [] ? [] : $this->database->select('bb_run', 'r')
      ->fields('r', ['uuid', 'started_at', 'closed_date', 'state', 'state_at_start', 'ticket_id', 'conductor_id'])
      ->condition('id', $ids, 'IN')
      ->orderBy('id')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $tickets = $this->readable('bb_ticket', array_column($runs, 'ticket_id'));
    $conductors = $this->readable('bb_conductor', array_column($runs, 'conductor_id'));
    $projects = $this->readable('bb_project', array_map(fn(ContentEntityInterface $ticket) => $ticket->get('project_id')->target_id, $tickets));
    $omitted = FALSE;
    $uuid = function (array $readable, mixed $id) use (&$omitted): ?string {
      $omitted = $omitted || ($id !== NULL && !isset($readable[$id]));
      return $id === NULL ? NULL : ($readable[$id] ?? NULL)?->uuid();
    };
    $data = array_map(fn(array $run) => [
      'id' => $run['uuid'],
      'started_at' => self::unix($run['started_at']),
      'closed_date' => self::unix($run['closed_date']),
      'state' => $run['state'],
      'state_at_start' => $run['state_at_start'],
      'ticket_id' => $uuid($tickets, $run['ticket_id']),
      'conductor_id' => $uuid($conductors, $run['conductor_id']),
    ], $runs);
    $ticket_rows = [];
    foreach ($tickets as $ticket) {
      $ticket_rows[] = [
        'id' => $ticket->uuid(),
        'identifier' => $ticket->get('identifier')->value,
        'title' => $ticket->label(),
        'project_id' => $uuid($projects, $ticket->get('project_id')->target_id),
      ];
    }
    return ExecutableResult::success(new TranslatableMarkup('@count runs.', ['@count' => count($data)]), [
      'data' => $data,
      'projects' => array_values(array_map(fn(EntityInterface $project) => [
        'id' => $project->uuid(),
        'name' => $project->label(),
      ], $projects)),
      'tickets' => $ticket_rows,
      'omitted' => $omitted,
      'next_offset' => $more ? $offset + $limit : NULL,
    ]);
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
    $ids = array_unique(array_filter($ids, fn($id) => $id !== NULL));
    if ($ids === []) {
      return [];
    }
    /** @var array<int|string, \Drupal\Core\Entity\ContentEntityInterface> $entities */
    $entities = $this->entities->getStorage($type)->loadMultiple($ids);
    return array_filter($entities, fn(EntityInterface $entity) => $entity->access('view', $this->currentUser));
  }

  /**
   * A stored timestamp column as Unix time.
   */
  private static function unix(mixed $timestamp): ?int {
    return $timestamp === NULL ? NULL : (int) $timestamp;
  }

  /**
   * Validates the window and page.
   *
   * @param array<string, mixed> $values
   *   The tool inputs.
   *
   * @return array{int, int, int, int}
   *   From and to as timestamps, limit and offset.
   *
   * @throws \InvalidArgumentException
   */
  private function selection(array $values): array {
    $from = self::instant($values['from'] ?? NULL);
    $to = self::instant($values['to'] ?? NULL);
    if ($to <= $from || $to - $from > 400 * 86400) {
      throw new \InvalidArgumentException('Select a window of at most 400 days, from before to.');
    }
    $limit = filter_var($values['limit'] ?? 500, FILTER_VALIDATE_INT, [
      'options' => ['min_range' => 1, 'max_range' => 1000],
    ]);
    $offset = filter_var($values['offset'] ?? 0, FILTER_VALIDATE_INT, [
      'options' => ['min_range' => 0, 'max_range' => PHP_INT_MAX - 1000],
    ]);
    if ($limit === FALSE || $offset === FALSE) {
      throw new \InvalidArgumentException('Invalid page limit or offset.');
    }
    return [$from, $to, $limit, $offset];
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
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    $access = AccessResult::allowedIf($account->isAuthenticated())->cachePerUser();
    return $return_as_object ? $access : $access->isAllowed();
  }

}
