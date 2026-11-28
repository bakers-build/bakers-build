<?php

declare(strict_types=1);

namespace Drupal\bb_core\Field;

/**
 * A computed field whose values a whole listing page computes in one go.
 *
 * A row renders its entity on its own, so a formatter never sees the page's
 * other rows. The `bb_rows` style hands every row entity here before the rows
 * render, and sets each value on its entity.
 */
interface PageComputedItemListInterface {

  /**
   * The field's value for each entity.
   *
   * @param array<int|string, \Drupal\Core\Entity\FieldableEntityInterface> $entities
   *   Saved entities of one type, keyed by ID.
   * @param string $field_name
   *   The computed field.
   *
   * @return array<int|string, mixed>
   *   The value per entity ID; NULL leaves the field empty.
   */
  public static function valuesFor(array $entities, string $field_name): array;

}
