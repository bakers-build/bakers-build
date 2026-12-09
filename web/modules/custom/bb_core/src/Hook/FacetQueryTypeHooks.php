<?php

declare(strict_types=1);

namespace Drupal\bb_core\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Lets every string facet's missing row select items without a value.
 */
final class FacetQueryTypeHooks {

  /**
   * Swaps the default string query type for the one whose missing is empty.
   *
   * @param string $backend_plugin_id
   *   The Search API backend plugin id.
   * @param array<string, string> $query_types
   *   The query type plugin ids, keyed by type.
   *
   * @SuppressWarnings("PHPMD.UnusedFormalParameter")
   */
  #[Hook('facets_search_api_query_type_mapping_alter')]
  public function queryTypeMappingAlter(string $backend_plugin_id, array &$query_types): void {
    if (($query_types['string'] ?? NULL) === 'search_api_string') {
      $query_types['string'] = 'bb_missing_is_empty_string';
    }
  }

}
