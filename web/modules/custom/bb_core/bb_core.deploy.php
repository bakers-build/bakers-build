<?php

/**
 * @file
 * Deploy hooks for bb_core; `drush deploy` runs them after the config import.
 */

declare(strict_types=1);

use Drupal\search_api\Entity\Index;

/**
 * Indexes every ticket, so `?parent=` lists sub-tickets without cron.
 *
 * A deploy hook rather than a post_update: the import that adds the
 * `parent_identifier` field runs after `updb`.
 *
 * @param array<string, mixed> $sandbox
 *   The batch state.
 */
function bb_core_deploy_index_ticket_parents(array &$sandbox): string {
  return _bb_core_deploy_index_tickets($sandbox, 'parent_identifier', 'the parent filter');
}

/**
 * Indexes every ticket, so its attention is searchable without cron.
 *
 * A deploy hook rather than a post_update: the import that adds the
 * `attention`, `frozen` and `conductor_owner_user_id` fields runs after `updb`.
 *
 * @param array<string, mixed> $sandbox
 *   The batch state.
 */
function bb_core_deploy_index_ticket_attention(array &$sandbox): string {
  return _bb_core_deploy_index_tickets($sandbox, 'attention', 'the attention filter');
}

/**
 * Indexes every ticket, so search finds words in its description.
 *
 * A deploy hook rather than a post_update: the import that adds the
 * `description` field runs after `updb`.
 *
 * @param array<string, mixed> $sandbox
 *   The batch state.
 */
function bb_core_deploy_index_ticket_descriptions(array &$sandbox): string {
  return _bb_core_deploy_index_tickets($sandbox, 'description', 'description search');
}

/**
 * Reindexes every ticket in batches once the index has the given field.
 *
 * @param array<string, mixed> $sandbox
 *   The batch state.
 * @param string $field
 *   The index field the import added.
 * @param string $purpose
 *   What the reindex serves, for the message.
 */
function _bb_core_deploy_index_tickets(array &$sandbox, string $field, string $purpose): string {
  $index = \Drupal::moduleHandler()->moduleExists('search_api') ? Index::load('bb_tickets') : NULL;
  if ($index === NULL || !$index->status() || $index->getField($field) === NULL) {
    $sandbox['#finished'] = 1;
    return sprintf('No ticket index with a %s field; nothing to index.', $field);
  }
  if (!isset($sandbox['indexed'])) {
    $index->reindex();
    $sandbox['indexed'] = 0;
  }
  $indexed = $index->indexItems(100);
  $sandbox['indexed'] += $indexed;
  $tracker = $index->getTrackerInstance();
  $total = $tracker->getTotalItemsCount();
  $remaining = $tracker->getRemainingItemsCount();
  // A pass that indexes nothing ends the hook, so a failing item cannot loop.
  $sandbox['#finished'] = $indexed === 0 || $remaining === 0 || $total === 0 ? 1 : 1 - $remaining / $total;
  return sprintf('Indexed %d tickets for %s.', $sandbox['indexed'], $purpose);
}
