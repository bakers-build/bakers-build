<?php

declare(strict_types=1);

namespace Drupal\bb_change_log;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Access\BbWorkspaceReadScopeInterface;
use Drupal\bb_core\Claim\ProjectChangesInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Which tickets, runs, threads and comments were added, changed or deleted.
 *
 * A row is written in the transaction of the change and has no number yet,
 * because transactions commit in another order than they write. The reader
 * numbers the rows it finds committed, so a late commit gets a later number
 * and nobody who asked before it misses it.
 */
final class ChangeLog implements ProjectChangesInterface {

  /**
   * The entity types the log covers.
   */
  public const array TYPES = ['bb_ticket', 'bb_run', 'bb_thread', 'bb_comment'];

  /**
   * How long an entry is kept, in seconds.
   */
  private const int KEEP = 30 * 86400;

  private const string TABLE = 'bb_change_log';

  /**
   * How many rows one statement numbers.
   */
  private const int CHUNK = 1000;

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    #[Autowire(service: 'lock')]
    private readonly LockBackendInterface $lock,
    private readonly KeyValueFactoryInterface $keyValue,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly BbWorkspaceReadScopeInterface $readScope,
  ) {
  }

  /**
   * Logs a new entity.
   */
  public function added(ContentEntityInterface $entity): void {
    $this->write('added', $entity->getEntityTypeId(), $this->places($entity->getEntityTypeId(), [(int) $entity->id()]));
  }

  /**
   * Logs changed entities; an id without a stored entity is skipped.
   *
   * @param string $type
   *   The entity type, one of self::TYPES.
   * @param list<int> $ids
   *   The entity ids.
   */
  public function changed(string $type, array $ids): void {
    $this->write('changed', $type, $this->places($type, $ids));
  }

  /**
   * Logs an entity that is gone, or gone from the project it names.
   */
  public function deleted(ContentEntityInterface $entity): void {
    // Its row is gone or already moved, so what it belongs to is asked.
    [$parent, $field] = match (TRUE) {
      $entity->hasField('project_id') => ['bb_project', 'project_id'],
      $entity->bundle() === 'thread' => ['bb_thread', 'thread_id'],
      default => ['bb_ticket', 'ticket_id'],
    };
    $places = $this->places($parent, [(int) $entity->get($field)->target_id]);
    $place = reset($places) ?: ['project_id' => NULL, 'workspace_id' => NULL];
    $this->write('deleted', $entity->getEntityTypeId(), [(int) $entity->id() => $place], $entity->uuid());
  }

  /**
   * What happened since a number, for what the account may read.
   *
   * @param int|null $last
   *   The number of the last answer, or NULL without one.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account that asks.
   * @param int $limit
   *   How many entries to read at most.
   *
   * @return array{changes: list<array{type: string, uuid: string, operation: string}>, last: int, more: bool, full_read: bool}
   *   One line per entity, the number to ask from next, whether more is
   *   waiting, and whether the client has to read everything once because the
   *   log cannot tell what it missed.
   */
  public function since(?int $last, AccountInterface $account, int $limit): array {
    $this->number(TRUE);
    $newest = $this->highest();
    $full = $last === NULL || !$this->covers($last, $newest);
    $query = $this->database->select(self::TABLE, 'l')->fields('l')
      ->condition('position', $newest, '<=')
      ->range(0, $full ? $limit : $limit + 1);
    if (!$this->readScope->isBypassed($account, 'bb_project')) {
      $projects = $this->readableProjects($account);
      if ($projects === []) {
        return ['changes' => [], 'last' => $newest, 'more' => FALSE, 'full_read' => $full];
      }
      $query->condition('project_id', $projects, 'IN');
    }
    if ($full) {
      $rows = array_reverse($query->orderBy('position', 'DESC')->execute()->fetchAll());
      return ['changes' => $this->lines($rows, $account), 'last' => $newest, 'more' => FALSE, 'full_read' => TRUE];
    }
    $rows = $query->condition('position', $last, '>')->orderBy('position')->execute()->fetchAll();
    if (!$this->covers($last, $newest)) {
      // Cron removed entries in the meantime.
      return $this->since(NULL, $account, $limit);
    }
    $more = count($rows) > $limit;
    $rows = array_slice($rows, 0, $limit);
    return [
      'changes' => $this->lines($rows, $account),
      'last' => $more ? (int) $rows[$limit - 1]->position : $newest,
      'more' => $more,
      'full_read' => FALSE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function newest(): int {
    $this->number(FALSE);
    return $this->highest();
  }

  /**
   * {@inheritdoc}
   */
  public function changedSince(int $projectId, int $last): ?array {
    $rows = $this->database->select(self::TABLE, 'l')->distinct()->fields('l', ['entity_type', 'entity_id'])
      ->condition('project_id', $projectId)
      ->condition('position', $last, '>')
      ->execute();
    $ids = [];
    foreach ($rows as $row) {
      $ids[$row->entity_type][] = (int) $row->entity_id;
    }
    // Afterwards: cron may have removed entries in the meantime.
    return $this->covers($last, $this->highest()) ? $ids : NULL;
  }

  /**
   * Removes the entries older than 30 days, never the newest one.
   */
  public function purge(): void {
    $this->number(TRUE);
    // By number, not by age: rows that committed late are older than their
    // neighbours, and a hole would go unnoticed.
    $keep = $this->position('MIN', 'changed', $this->time->getRequestTime() - self::KEEP, '>=')
      ?? $this->position('MAX');
    $removed = $keep === NULL ? NULL : $this->position('MAX', 'position', $keep, '<');
    if ($removed === NULL) {
      return;
    }
    // First: a client that asks in between reads everything once too often.
    $state = $this->state();
    $this->store()->set('state', ['floor' => max($removed, $state['floor'])] + $state);
    $this->database->delete(self::TABLE)->condition('position', $removed, '<=')->execute();
  }

  /**
   * Whether the log still holds everything that came after this number.
   */
  private function covers(int $last, int $newest): bool {
    $state = $this->state();
    return $last >= $state['floor'] && $last <= $newest && $state['hooks'] === $this->hooks();
  }

  /**
   * The highest number given out.
   */
  private function highest(): int {
    return max($this->position('MAX') ?? 0, $this->state()['floor']);
  }

  /**
   * The lowest or highest number, optionally of the rows that match.
   */
  private function position(string $function, ?string $field = NULL, ?int $value = NULL, string $operator = '='): ?int {
    // Without a condition on the empty numbers, which MIN and MAX skip anyway:
    // with it the database reads the whole index.
    $query = $this->database->select(self::TABLE, 'l');
    if ($field !== NULL) {
      $query->condition($field, $value, $operator);
    }
    $query->addExpression("$function(position)");
    $position = $query->execute()->fetchField();
    return is_numeric($position) ? (int) $position : NULL;
  }

  /**
   * Gives every committed row without a number the next one.
   *
   * @param bool $wait
   *   Whether to wait for another reader that is numbering right now. Whoever
   *   does not wait learns of the newest rows with its next question.
   */
  private function number(bool $wait): void {
    if ($this->unnumbered() === [] && $this->state()['hooks'] === $this->hooks()) {
      return;
    }
    if (!$this->lock->acquire(self::TABLE)
      && (!$wait || $this->lock->wait(self::TABLE, 10) || !$this->lock->acquire(self::TABLE))) {
      return;
    }
    try {
      while (($ids = $this->unnumbered()) !== []) {
        // Only by id: a condition on the empty number would wait for the
        // writes that are still open.
        $offset = $this->highest() + 1 - $ids[0];
        $this->database->update(self::TABLE)
          ->expression('position', "id + ($offset)")
          ->condition('id', $ids, 'IN')
          ->execute();
        // Also renews it. Whoever lost it must not give out late numbers.
        if (!$this->lock->acquire(self::TABLE)) {
          return;
        }
      }
      $hooks = $this->hooks();
      if ($this->state()['hooks'] !== $hooks) {
        $this->store()->set('state', ['floor' => $this->highest() + 1, 'hooks' => $hooks]);
      }
    }
    finally {
      $this->lock->release(self::TABLE);
    }
  }

  /**
   * The oldest committed rows without a number.
   *
   * @return list<int>
   *   Row ids, ascending.
   */
  private function unnumbered(): array {
    return array_values(array_map('intval', $this->database->select(self::TABLE, 'l')->fields('l', ['id'])
      ->isNull('position')->orderBy('id')->range(0, self::CHUNK)->execute()->fetchCol()));
  }

  /**
   * Below which number the log is incomplete, and after which hooks.
   *
   * @return array{floor: int, hooks: string}
   *   The stored state.
   */
  private function state(): array {
    return $this->store()->get('state', ['floor' => 0, 'hooks' => '']);
  }

  /**
   * Where the state is stored.
   */
  private function store(): KeyValueStoreInterface {
    return $this->keyValue->get(self::TABLE);
  }

  /**
   * Stands for the update, post-update and deploy hooks that have run.
   *
   * They may write past the log, so a new value means it is incomplete.
   */
  private function hooks(): string {
    $schema = $this->keyValue->get('system.schema')->getAll();
    ksort($schema);
    return hash('xxh128', serialize([
      $schema,
      $this->keyValue->get('post_update')->get('existing_updates'),
      $this->keyValue->get('deploy_hook')->get('existing_updates'),
    ]));
  }

  /**
   * The projects whose entries the account may see.
   *
   * The entity access on top of the read scope: a team seat without a rank in
   * that workspace lists the project, but opens nothing in it.
   *
   * @return list<int>
   *   Project ids.
   */
  private function readableProjects(AccountInterface $account): array {
    $projects = $this->entityTypeManager->getStorage('bb_project')->loadMultiple($this->readScope->projectIds($account));
    return array_keys(array_filter($projects, static fn (EntityInterface $project): bool => $project->access('view', $account)));
  }

  /**
   * One line per entity: what a client has to do about it.
   *
   * @param array<object{entity_type: string, entity_id: int|string, operation: string, uuid: string|null}> $rows
   *   Rows in the order of their numbers.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account that asks.
   *
   * @return list<array{type: string, uuid: string, operation: string}>
   *   The lines, without existing entities the account may not view.
   */
  private function lines(array $rows, AccountInterface $account): array {
    $found = [];
    foreach ($rows as $row) {
      $before = $found[$row->entity_type][$row->entity_id]['operation'] ?? NULL;
      $found[$row->entity_type][$row->entity_id] = [
        'operation' => $before === 'added' && $row->operation === 'changed' ? 'added' : $row->operation,
        'uuid' => $row->uuid,
      ];
    }
    $lines = [];
    foreach ($found as $type => $entries) {
      $present = array_filter($entries, static fn (array $entry): bool => $entry['operation'] !== 'deleted');
      $entities = $this->entityTypeManager->getStorage($type)->loadMultiple(array_keys($present));
      foreach ($entries as $id => $entry) {
        // One that is gone by now follows as deleted.
        $uuid = isset($present[$id])
          ? (($entities[$id] ?? NULL)?->access('view', $account) ? $entities[$id]->uuid() : NULL)
          : $entry['uuid'];
        if ($uuid !== NULL) {
          $lines[] = ['type' => $type, 'uuid' => $uuid, 'operation' => $entry['operation']];
        }
      }
    }
    return $lines;
  }

  /**
   * The project and workspace of stored entities.
   *
   * @param string $type
   *   One of self::TYPES, or bb_project.
   * @param list<int> $ids
   *   The entity ids.
   *
   * @return array<int, array{project_id: int|string|null, workspace_id: int|string|null}>
   *   The places by entity id; an id without a stored entity is absent.
   */
  private function places(string $type, array $ids): array {
    $query = $this->database->select($type, 'e');
    $query->addField('e', 'id');
    $project = match ($type) {
      'bb_project' => 'e.id',
      'bb_ticket', 'bb_thread' => 'e.project_id',
      'bb_comment' => 't.project_id',
      default => 'COALESCE(t.project_id, h.project_id)',
    };
    if ($type === 'bb_comment' || $type === 'bb_run') {
      $query->leftJoin('bb_ticket', 't', '[t].[id] = [e].[ticket_id]');
    }
    if ($type === 'bb_run') {
      $query->leftJoin('bb_thread', 'h', '[h].[id] = [e].[thread_id]');
    }
    $query->leftJoin('bb_project', 'p', "p.id = $project");
    $query->leftJoin('bb_group', 'g', '[g].[id] = [p].[group_id]');
    $query->addField('p', 'id', 'project_id');
    $query->addField('g', 'workspace_id');
    return $query->condition('e.id', $ids, 'IN')->execute()->fetchAllAssoc('id', FetchAs::Associative);
  }

  /**
   * Writes one row per entity, without a number.
   *
   * @param string $operation
   *   Either added, changed or deleted.
   * @param string $type
   *   The entity type.
   * @param array<int, array{project_id: int|string|null, workspace_id: int|string|null}> $places
   *   Project and workspace by entity id.
   * @param string|null $uuid
   *   The UUID of an entity that can no longer be asked.
   */
  private function write(string $operation, string $type, array $places, ?string $uuid = NULL): void {
    if ($places === []) {
      return;
    }
    $insert = $this->database->insert(self::TABLE)
      ->fields(['workspace_id', 'project_id', 'entity_type', 'entity_id', 'operation', 'changed', 'uuid']);
    foreach ($places as $id => $place) {
      $insert->values([
        $place['workspace_id'],
        $place['project_id'],
        $type,
        $id,
        $operation,
        $this->time->getCurrentTime(),
        $uuid,
      ]);
    }
    $insert->execute();
  }

}
