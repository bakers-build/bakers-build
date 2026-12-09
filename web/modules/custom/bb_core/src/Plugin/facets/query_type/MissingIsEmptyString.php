<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\facets\query_type;

use Drupal\facets\Plugin\facets\query_type\SearchApiString;
use Drupal\search_api\Query\QueryInterface;

/**
 * A string facet whose missing value selects items without a value.
 *
 * Contrib submits the missing row as "none of the values offered when it was
 * picked", which goes stale once other filters change and lets newly offered
 * values through. Here it means "the field is empty", whatever it lists.
 *
 * @FacetsQueryType(
 *   id = "bb_missing_is_empty_string",
 *   label = @Translation("String, missing means empty"),
 * )
 */
final class MissingIsEmptyString extends SearchApiString {

  /**
   * {@inheritdoc}
   */
  protected function addActiveItemCondition(QueryInterface $query, $filter, string $value, bool $exclude): void {
    if (!str_starts_with($value, '!(')) {
      parent::addActiveItemCondition($query, $filter, $value, $exclude);
      return;
    }
    $filter->addCondition($this->facet->getFieldIdentifier(), NULL, $exclude ? '<>' : '=');
  }

}
