<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\facets;

use Drupal\facets\Processor\ProcessorInterface;
use Drupal\facets\Result\Result;
use Drupal\facets_exposed_filters\Plugin\views\filter\FacetsFilter;

/**
 * Labels for chosen facet values the facet returned no result for.
 *
 * With `min_count: 1` a facet whose result set is empty has no result to name
 * a chosen value by, so the picker and the chip would read the raw value
 * (`working`, `2`). The facet's own build processors label it instead, as they
 * label a result (BAKERS-466).
 */
final class ChosenFacetLabels {

  /**
   * Display labels keyed by raw value; a value the processors drop is absent.
   *
   * @param \Drupal\facets_exposed_filters\Plugin\views\filter\FacetsFilter $filter
   *   The facet filter.
   * @param array<int, string> $values
   *   The raw values.
   *
   * @return array<string, string>
   *   Display labels keyed by raw value.
   */
  public static function forValues(FacetsFilter $filter, array $values): array {
    if ($values === []) {
      return [];
    }
    // shortcut: FacetsFilter::getFacet() is private; replace with a public
    // accessor when contrib offers one.
    $facet = (new \ReflectionMethod($filter, 'getFacet'))->invoke($filter);
    $results = array_map(static function (string $value) use ($facet): Result {
      $result = new Result($facet, $value, $value, 0);
      // The missing row submits "!(<other values>)"; processors name it by
      // the facet's missing label.
      $result->setMissing(str_starts_with($value, '!('));
      return $result;
    }, $values);
    foreach ($facet->getProcessorsByStage(ProcessorInterface::STAGE_BUILD) as $processor) {
      $results = $processor->build($facet, $results);
    }
    $labels = [];
    foreach ($results as $result) {
      $labels[(string) $result->getRawValue()] = (string) $result->getDisplayValue();
    }
    return $labels;
  }

}
