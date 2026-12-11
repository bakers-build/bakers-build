<?php

declare(strict_types=1);

namespace Drupal\bb_core\Field;

use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Field\Plugin\Field\FieldType\TimestampItem;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TypedData\DataDefinition;

/**
 * A timestamp item whose value makes a JSON:API normalization uncacheable.
 *
 * A ticket's next attempt ends with time alone, which no cache tag tracks;
 * max-age 0 keeps a cached normalization from serving a past retry time.
 */
final class UncachedTimestampItem extends TimestampItem {

  /**
   * {@inheritdoc}
   *
   * @return array<string, \Drupal\Core\TypedData\DataDefinitionInterface>
   *   The parent's single `value` property, served as UncachedTimestampData.
   */
  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition): array {
    return [
      'value' => DataDefinition::create('timestamp')
        ->setLabel(new TranslatableMarkup('Timestamp value'))
        ->setRequired(TRUE)
        ->setClass(UncachedTimestampData::class),
    ];
  }

}
