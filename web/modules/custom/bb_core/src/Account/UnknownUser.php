<?php

declare(strict_types=1);

namespace Drupal\bb_core\Account;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\EntityLastInstalledSchemaRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\bb_core\Claim\ProjectChangesInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Plugin\search_api\datasource\ContentEntityTrackingManager;
use Drupal\user\UserInterface;

/**
 * The one blocked account that stands in as the author for deleted accounts.
 *
 * A reference to a missing user fails ValidReference, and uid 0 would match a
 * signed-out visitor in owner checks, so what a deleted account wrote moves
 * here instead.
 */
final class UnknownUser {

  /**
   * Identifies the account on every site.
   */
  public const string UUID = '5f0c1a52-6c0e-4f0b-9d5a-0d1e7e6b0a11';

  /**
   * Its account name, shown as the author.
   */
  public const string NAME = 'Unknown user';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityLastInstalledSchemaRepositoryInterface $installedSchema,
    private readonly Connection $database,
    private readonly CacheTagsInvalidatorInterface $cacheTags,
    private readonly ?ContentEntityTrackingManager $searchTracking = NULL,
    private readonly ?ProjectChangesInterface $changes = NULL,
  ) {}

  /**
   * Whether this is the stand-in account.
   */
  public static function matches(UserInterface $user): bool {
    return $user->uuid() === self::UUID;
  }

  /**
   * The stand-in account, created when it does not exist.
   */
  public function ensure(): UserInterface {
    $storage = $this->entityTypeManager->getStorage('user');
    $users = $storage->loadByProperties(['uuid' => self::UUID]);
    $user = reset($users);
    if (!$user instanceof UserInterface) {
      $user = $storage->create(['uuid' => self::UUID, 'name' => self::NAME, 'status' => 0]);
      assert($user instanceof UserInterface);
      $user->save();
    }
    return $user;
  }

  /**
   * The entities that reference the account, by entity type.
   *
   * @return array<string, list<int|string>>
   *   Entity ids keyed by entity type id; types without a reference are absent.
   */
  private function references(int $uid): array {
    $found = [];
    foreach ($this->columns() as [$type, $table, $idColumn, $column]) {
      $ids = $this->database->select($table, 't')->distinct()
        ->fields('t', [$idColumn])
        ->condition($column, $uid)
        ->execute()?->fetchCol() ?? [];
      if ($ids !== []) {
        $found[$type] = array_values(array_unique([...$found[$type] ?? [], ...$ids]));
      }
    }
    return $found;
  }

  /**
   * Moves every stored reference to the account to the stand-in.
   *
   * Direct writes: change dates stay, no webhook fires and locked records,
   * such as billed worklogs, move too.
   *
   * shortcut: runs in the request, move it to a queue when an account with
   * very many records times out. A request that loaded an entity earlier may
   * write the old uid back, move once more after the commit if that happens.
   */
  public function takeOver(int $uid): void {
    $target = (int) $this->ensure()->id();
    if ($uid === $target) {
      throw new \InvalidArgumentException('The unknown user cannot be replaced by itself.');
    }
    $transaction = $this->database->startTransaction();
    try {
      $references = $this->references($uid);
      foreach ($this->columns() as [$type, $table, , $column]) {
        if (isset($references[$type])) {
          $this->database->update($table)->fields([$column => $target])->condition($column, $uid)->execute();
        }
      }
      // After the outermost commit, so no reader caches the old author again.
      $this->database->transactionManager()->addPostTransactionCallback(function (bool $success) use ($references): void {
        if ($success) {
          $this->refresh($references);
        }
      });
    }
    catch (\Throwable $error) {
      $transaction->rollBack();
      throw $error;
    }
  }

  /**
   * Drops the caches of the moved entities, reports and reindexes them.
   *
   * @param array<string, list<int|string>> $references
   *   Entity ids keyed by entity type id.
   */
  private function refresh(array $references): void {
    $tags = [];
    foreach ($references as $type => $ids) {
      $definition = $this->entityTypeManager->getDefinition($type);
      assert($definition !== NULL);
      $this->entityTypeManager->getStorage($type)->resetCache($ids);
      $this->changes?->changed($type, array_map('intval', $ids));
      $tags = [...$tags, ...$definition->getListCacheTags(), ...Cache::buildTags($type, $ids)];
    }
    $this->cacheTags->invalidateTags($tags);
    $this->reindex($references);
  }

  /**
   * Queues the moved entities for the search indexes that hold them.
   *
   * @param array<string, list<int|string>> $references
   *   Entity ids keyed by entity type id.
   */
  private function reindex(array $references): void {
    if ($this->searchTracking === NULL) {
      return;
    }
    // The ticket index also holds the owner of each ticket's runner.
    if (isset($references['bb_conductor'])) {
      $tickets = $this->entityTypeManager->getStorage('bb_ticket')->getQuery()->accessCheck(FALSE)
        ->condition('conductor_id', $references['bb_conductor'], 'IN')
        ->execute();
      $references['bb_ticket'] = array_values(array_unique([...$references['bb_ticket'] ?? [], ...$tickets]));
    }
    $indexed = [];
    foreach ($this->entityTypeManager->getStorage('search_api_index')->loadByProperties(['status' => TRUE]) as $index) {
      assert($index instanceof IndexInterface);
      $indexed = [...$indexed, ...$index->getDatasourceIds()];
    }
    foreach ($references as $type => $ids) {
      if (!in_array('entity:' . $type, $indexed, TRUE)) {
        continue;
      }
      foreach ($this->entityTypeManager->getStorage($type)->loadMultiple($ids) as $entity) {
        assert($entity instanceof ContentEntityInterface);
        $this->searchTracking->trackEntityChange($entity);
      }
    }
  }

  /**
   * Every stored column holding a user reference.
   *
   * @return iterable<array{0: string, 1: string, 2: string, 3: string}>
   *   Entity type id, table, entity id column and reference column.
   */
  private function columns(): iterable {
    foreach ($this->entityTypeManager->getDefinitions() as $type => $definition) {
      $mapping = $definition instanceof ContentEntityTypeInterface ? $this->tableMapping($type) : NULL;
      if ($mapping === NULL) {
        continue;
      }
      $references = array_filter(
        $this->installedSchema->getLastInstalledFieldStorageDefinitions($type),
        static fn ($field): bool => $field->getSetting('target_type') === 'user' && !$field->hasCustomStorage(),
      );
      foreach ($references as $name => $field) {
        $idColumn = $mapping->requiresDedicatedTableStorage($field) ? 'entity_id' : (string) $definition->getKey('id');
        foreach ($mapping->getAllFieldTableNames($name) as $table) {
          yield [$type, $table, $idColumn, $mapping->getFieldColumnName($field, 'target_id')];
        }
      }
    }
  }

  /**
   * The table mapping of an installed entity type with SQL storage.
   */
  private function tableMapping(string $type): ?DefaultTableMapping {
    if ($this->installedSchema->getLastInstalledDefinition($type) === NULL) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage($type);
    $mapping = $storage instanceof SqlContentEntityStorage ? $storage->getTableMapping() : NULL;
    return $mapping instanceof DefaultTableMapping ? $mapping : NULL;
  }

}
