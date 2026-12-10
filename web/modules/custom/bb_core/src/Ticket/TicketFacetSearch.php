<?php

declare(strict_types=1);

namespace Drupal\bb_core\Ticket;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Plugin\facets\processor\TicketParentLabelProcessor;
use Drupal\bb_core\Workflow\TypeWorkflows;
use Drupal\search_api\Query\ResultSetInterface;

/**
 * Filters and counts readable tickets on the ticket index.
 *
 * The index's read-scope processor narrows every query to the current user's
 * projects, so rows, total and facet counts share one scope.
 */
final class TicketFacetSearch {

  /**
   * Filter and facet names: the index field and the kind of value.
   *
   * The kind is an entity type (values are UUIDs), 'options' (ids with
   * labels) or 'parent' (ticket identifiers). The names follow the URL
   * identifiers of the ticket view; conductor_owner is the conductor's
   * owner, owner the ticket's.
   */
  private const NAMES = [
    'assignee' => ['assignee_user_id', 'user'],
    'owner' => ['owner_user_id', 'user'],
    'group' => ['group_id', 'bb_group'],
    'label' => ['labels', 'bb_term'],
    'priority' => ['priority', 'options'],
    'project' => ['project_id', 'bb_project'],
    'template' => ['template_id', 'bb_ticket_template'],
    'team' => ['project_team_ids', 'bb_team'],
    'state' => ['state', 'options'],
    'parent' => ['parent_identifier', 'parent'],
    'workflow' => ['workflow', 'options'],
    'conductor' => ['conductor_id', 'bb_conductor'],
    'conductor_owner' => ['conductor_owner_user_id', 'user'],
    'attention' => ['attention', 'options'],
    'reviewer' => ['reviewers_user_id', 'user'],
  ];

  /**
   * Attention values and their labels.
   */
  private const ATTENTION = [
    'review_submitted' => 'Review submitted',
    'review' => 'Review',
    'plan_ready' => 'Plan ready',
    'question' => 'Question',
  ];

  /**
   * Rows returned at most.
   */
  private const LIMIT = 50;

  /**
   * The assignee value of a ticket without an assignee.
   */
  private const UNASSIGNED = 'none';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityFieldManagerInterface $entityFieldManager,
  ) {
  }

  /**
   * Runs one filtered, faceted index query.
   *
   * @param array<string, mixed> $filters
   *   Keys from self::NAMES (lists, any matches) and closed and frozen
   *   (booleans); all must hold. A NULL value counts as absent.
   * @param list<string> $facets
   *   Facet names from self::NAMES.
   * @param int|null $projectId
   *   A readable project to stay within, or NULL for all readable ones.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account behind the conductor read check.
   *
   * @return array{ids: list<int>, total: int, facets: array<string, list<array<string, mixed>>>}
   *   Ticket ids newest first, the match count and the buckets per facet.
   *
   * @throws \InvalidArgumentException
   *   On an unknown or empty filter, value or facet.
   */
  public function search(array $filters, array $facets, ?int $projectId, AccountInterface $account): array {
    $unknown = array_diff($facets, array_keys(self::NAMES));
    if ($unknown) {
      throw new \InvalidArgumentException(sprintf('Unknown facet %s; use %s.', implode(', ', $unknown), implode(', ', array_keys(self::NAMES))));
    }
    $index = $this->entityTypeManager->getStorage('search_api_index')->load('bb_tickets');
    if ($index === NULL) {
      throw new \InvalidArgumentException('The ticket index is not available; search with query or branch_name.');
    }
    $query = $index->query();
    foreach ($this->conditions($filters, $account) as [$field, $value, $operator, $orMissing]) {
      if (!$orMissing) {
        $query->addCondition($field, $value, $operator);
        continue;
      }
      // A ticket without a value, or with one of the given values.
      $group = $query->createConditionGroup('OR');
      $group->addCondition($field, NULL);
      if ($value !== []) {
        $group->addCondition($field, $value, $operator);
      }
      $query->addConditionGroup($group);
    }
    if ($projectId !== NULL) {
      $query->addCondition('project_id', $projectId);
    }
    if ($facets) {
      $query->setOption('search_api_facets', array_map(static fn (string $facet): array => [
        'field' => self::NAMES[$facet][0],
        'limit' => 0,
        'min_count' => 1,
        'missing' => $facet === 'assignee',
        'operator' => 'and',
      ], array_combine($facets, $facets)));
    }
    $query->sort('ticket_id', 'DESC');
    $query->range(0, self::LIMIT);
    return $this->answer($query->execute(), $facets);
  }

  /**
   * Rows, total and buckets of an executed query.
   *
   * @param \Drupal\search_api\Query\ResultSetInterface $results
   *   The results.
   * @param list<string> $facets
   *   The asked facets.
   *
   * @return array{ids: list<int>, total: int, facets: array<string, list<array<string, mixed>>>}
   *   As search() returns.
   */
  private function answer(ResultSetInterface $results, array $facets): array {
    $ids = [];
    foreach (array_keys($results->getResultItems()) as $item) {
      // An item id is entity:bb_ticket/<id>:<langcode>.
      $ids[] = (int) explode(':', explode('/', $item)[1] ?? '')[0];
    }
    $raw = $results->getExtraData('search_api_facets', []);
    $buckets = [];
    foreach ($facets as $facet) {
      $counts = [];
      $missing = 0;
      foreach ($raw[$facet] ?? [] as $row) {
        $value = trim((string) $row['filter'], '"');
        // The backend names the tickets without a value '!'.
        if ($value === '!') {
          $missing = (int) $row['count'];
          continue;
        }
        // An empty attention is indexed as '', and needs no bucket.
        if ($value !== '') {
          $counts[$value] = (int) $row['count'];
        }
      }
      $buckets[$facet] = $this->buckets($facet, $counts, $missing);
    }
    return ['ids' => $ids, 'total' => (int) $results->getResultCount(), 'facets' => $buckets];
  }

  /**
   * The index conditions the filters ask for.
   *
   * @param array<string, mixed> $filters
   *   The filters.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account behind the conductor read check.
   *
   * @return list<array{string, mixed, string, bool}>
   *   Field, value, operator and whether a ticket without a value matches
   *   too, per condition.
   */
  private function conditions(array $filters, AccountInterface $account): array {
    $conditions = [];
    foreach (array_filter($filters, static fn ($value): bool => $value !== NULL) as $key => $value) {
      if ($key === 'closed' || $key === 'frozen') {
        // The database backend stores booleans as 0 and 1.
        $conditions[] = is_bool($value)
          ? [$key, (int) $value, '=', FALSE]
          : throw new \InvalidArgumentException(sprintf('%s takes true or false.', $key));
        continue;
      }
      if (!isset(self::NAMES[$key])) {
        throw new \InvalidArgumentException(sprintf('Unknown filter %s; use %s, closed or frozen.', $key, implode(', ', array_keys(self::NAMES))));
      }
      [$field, $kind] = self::NAMES[$key];
      $values = $this->list($key, $value);
      $orMissing = $key === 'assignee' && in_array(self::UNASSIGNED, $values, TRUE);
      $values = array_values(array_diff($values, $orMissing ? [self::UNASSIGNED] : []));
      $ids = $values === [] ? [] : match ($kind) {
        'parent' => $values,
        'options' => $this->known($key, $values, array_map('strval', array_keys($this->options($key)))),
        'bb_conductor' => $this->conductorIds($values, $account),
        default => $this->entityIds($key, $kind, $values),
      };
      $conditions[] = [$field, $ids, 'IN', $orMissing];
    }
    return $conditions;
  }

  /**
   * The labels of an options name, keyed by value.
   *
   * @return array<int|string, string>
   *   Labels by value.
   */
  private function options(string $name): array {
    return match ($name) {
      'state' => TypeWorkflows::ticketStateOptions(),
      'workflow' => TypeWorkflows::ticketWorkflowOptions(),
      'priority' => $this->entityFieldManager->getBaseFieldDefinitions('bb_ticket')['priority']->getSetting('allowed_values'),
      'attention' => self::ATTENTION,
      default => [],
    };
  }

  /**
   * Entity ids for UUIDs that exist; labels must be terms of label.
   *
   * Existence is all that is checked: the read scope narrows the tickets
   * anyway, so a filter on an unreadable entity counts nothing.
   *
   * @param string $key
   *   The filter name.
   * @param string $type
   *   The entity type.
   * @param list<string> $uuids
   *   The UUIDs.
   *
   * @return list<int>
   *   Entity ids.
   */
  private function entityIds(string $key, string $type, array $uuids): array {
    $properties = ['uuid' => $uuids] + ($type === 'bb_term' ? ['vid' => 'label'] : []);
    $found = [];
    foreach ($this->entityTypeManager->getStorage($type)->loadByProperties($properties) as $entity) {
      $found[$entity->uuid()] = (int) $entity->id();
    }
    $missing = array_diff($uuids, array_keys($found));
    if ($missing) {
      throw new \InvalidArgumentException(sprintf('No %s %s.', $key, implode(', ', $missing)));
    }
    return array_values($found);
  }

  /**
   * A filter's non-empty list of strings.
   *
   * @return list<string>
   *   The values.
   */
  private function list(string $key, mixed $value): array {
    if (!is_array($value) || $value === []) {
      throw new \InvalidArgumentException(sprintf('%s takes a non-empty list.', $key));
    }
    return array_values(array_map('strval', $value));
  }

  /**
   * The values, each one of the allowed.
   *
   * @param string $key
   *   The filter name.
   * @param list<string> $values
   *   The given values.
   * @param list<string> $allowed
   *   The allowed values.
   *
   * @return list<string>
   *   The values.
   */
  private function known(string $key, array $values, array $allowed): array {
    $unknown = array_diff($values, $allowed);
    if ($unknown) {
      throw new \InvalidArgumentException(sprintf('Unknown %s %s; use %s.', $key, implode(', ', $unknown), implode(', ', $allowed)));
    }
    return $values;
  }

  /**
   * Conductor ids for UUIDs the account may read, in a project it may read.
   *
   * @param list<string> $uuids
   *   Conductor UUIDs.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The reader.
   *
   * @return list<int>
   *   Conductor ids.
   */
  private function conductorIds(array $uuids, AccountInterface $account): array {
    $storage = $this->entityTypeManager->getStorage('bb_conductor');
    $found = [];
    foreach ($storage->loadByProperties(['uuid' => $uuids]) as $conductor) {
      $project = $conductor instanceof ContentEntityInterface ? $conductor->get('project_id')->entity : NULL;
      if ($conductor->access('view', $account) && $project instanceof EntityInterface && $project->access('view', $account)) {
        $found[$conductor->uuid()] = (int) $conductor->id();
      }
    }
    $missing = array_diff($uuids, array_keys($found));
    if ($missing) {
      throw new \InvalidArgumentException(sprintf('Runner %s does not exist or is not readable.', implode(', ', $missing)));
    }
    return array_values($found);
  }

  /**
   * The buckets of one facet, most tickets first, then by label.
   *
   * @param string $facet
   *   The facet name.
   * @param array<string, int> $counts
   *   Ticket counts by indexed value.
   * @param int $missing
   *   Tickets without a value; only assignee counts them.
   *
   * @return list<array<string, mixed>>
   *   One bucket per value.
   */
  private function buckets(string $facet, array $counts, int $missing): array {
    $kind = self::NAMES[$facet][1];
    $buckets = match ($kind) {
      'bb_conductor' => $this->conductorBuckets($counts),
      'options' => $this->labelBuckets($this->options($facet), $counts),
      'parent' => $this->labelBuckets(TicketParentLabelProcessor::labels($this->entityTypeManager, array_map('strval', array_keys($counts))), $counts),
      default => $this->entityBuckets($kind, $counts),
    };
    if ($missing > 0) {
      $buckets[] = ['value' => self::UNASSIGNED, 'label' => 'Unassigned', 'count' => $missing];
    }
    usort($buckets, static fn (array $a, array $b): int => [$b['count'], $a['label']] <=> [$a['count'], $b['label']]);
    return $buckets;
  }

  /**
   * Buckets labelled from a fixed list.
   *
   * @param array<int|string, string> $labels
   *   Labels by value.
   * @param array<string, int> $counts
   *   Counts by value.
   *
   * @return list<array<string, mixed>>
   *   The buckets.
   */
  private function labelBuckets(array $labels, array $counts): array {
    $buckets = [];
    foreach ($counts as $value => $count) {
      $value = (string) $value;
      $buckets[] = ['value' => $value, 'label' => $labels[$value] ?? $value, 'count' => $count];
    }
    return $buckets;
  }

  /**
   * Buckets of entities by id, valued by UUID.
   *
   * @param string $type
   *   The entity type.
   * @param array<string, int> $counts
   *   Counts by entity id.
   *
   * @return list<array<string, mixed>>
   *   The buckets.
   */
  private function entityBuckets(string $type, array $counts): array {
    $buckets = [];
    foreach ($this->entityTypeManager->getStorage($type)->loadMultiple(array_keys($counts)) as $id => $entity) {
      $buckets[] = ['value' => $entity->uuid(), 'label' => (string) $entity->label(), 'count' => $counts[$id]];
    }
    return $buckets;
  }

  /**
   * Conductor buckets with the owner and the machine.
   *
   * @param array<string, int> $counts
   *   Counts by conductor id.
   *
   * @return list<array<string, mixed>>
   *   The buckets.
   */
  private function conductorBuckets(array $counts): array {
    $buckets = [];
    foreach ($this->entityTypeManager->getStorage('bb_conductor')->loadMultiple(array_keys($counts)) as $id => $conductor) {
      assert($conductor instanceof ContentEntityInterface);
      $owner = $conductor->get('owner_user_id')->entity;
      $machine = $conductor->get('machine')->entity;
      $buckets[] = [
        'value' => $conductor->uuid(),
        'label' => (string) $conductor->label(),
        'count' => $counts[$id],
        // A deleted owner or machine leaves a dangling id: null, not a fatal.
        'owner' => $owner ? ['uuid' => $owner->uuid(), 'name' => (string) $owner->label()] : NULL,
        'machine' => $machine ? ['uuid' => $machine->uuid(), 'name' => (string) $machine->label()] : NULL,
      ];
    }
    return $buckets;
  }

}
