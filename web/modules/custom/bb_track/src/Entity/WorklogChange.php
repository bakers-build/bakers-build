<?php

declare(strict_types=1);

namespace Drupal\bb_track\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_track\Access\WorklogChangeAccess;
use Drupal\bb_track\Access\WorklogChangeQueryAccessHandler;

/**
 * One field of a worklog changed by someone other than its author.
 *
 * Only WorklogChanges writes these rows.
 */
#[ContentEntityType(
  id: 'bb_track_worklog_change',
  label: new TranslatableMarkup('Worklog change'),
  entity_keys: ['id' => 'id', 'uuid' => 'uuid'],
  handlers: [
    'access' => WorklogChangeAccess::class,
    'query_access' => WorklogChangeQueryAccessHandler::class,
  ],
  base_table: 'bb_track_worklog_change',
)]
final class WorklogChange extends ContentEntityBase {

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['worklog_id'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Worklog'))->setRequired(TRUE)->setSetting('target_type', 'bb_track_worklog');
    $fields['editor_id'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Editor'))->setRequired(TRUE)->setSetting('target_type', 'user');
    $fields['created'] = BaseFieldDefinition::create('created')->setLabel(new TranslatableMarkup('Changed at'));
    $fields['field'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Field'))->setRequired(TRUE)->setSetting('max_length', 32);
    $fields['old_value'] = BaseFieldDefinition::create('string_long')->setLabel(new TranslatableMarkup('Old value'));
    $fields['new_value'] = BaseFieldDefinition::create('string_long')->setLabel(new TranslatableMarkup('New value'));
    return $fields;
  }

}
