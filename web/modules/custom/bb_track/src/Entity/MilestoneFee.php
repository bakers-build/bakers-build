<?php

declare(strict_types=1);

namespace Drupal\bb_track\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_track\Access\MilestoneFeeAccess;
use Drupal\bb_track\Access\WorklogChangeQueryAccessHandler;
use Drupal\bb_track\Storage\MilestoneFeeStorage;

/**
 * What an account of fee kind Milestones bills for one project milestone.
 *
 * Only AccountFees writes these rows; the planned date is the milestone's.
 */
#[ContentEntityType(
  id: 'bb_track_milestone_fee',
  label: new TranslatableMarkup('Milestone fee'),
  entity_keys: ['id' => 'id', 'uuid' => 'uuid'],
  handlers: [
    'storage' => MilestoneFeeStorage::class,
    'access' => MilestoneFeeAccess::class,
    'query_access' => WorklogChangeQueryAccessHandler::class,
  ],
  base_table: 'bb_track_milestone_fee',
)]
final class MilestoneFee extends ContentEntityBase {

  /**
   * Set by AccountFees after its checks; other writes are refused.
   */
  public bool $checkedWrite = FALSE;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['account_id'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Billing account'))->setRequired(TRUE)->setSetting('target_type', 'bb_track_account');
    $fields['milestone_id'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Milestone'))->setRequired(TRUE)->setSetting('target_type', 'bb_milestone');
    $fields['fee'] = BaseFieldDefinition::create('decimal')
      ->setLabel(new TranslatableMarkup('Fee'))->setRequired(TRUE)->setSetting('precision', 12)->setSetting('scale', 2);
    $fields['weight'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Order'))->setRequired(TRUE)->setDefaultValue(0);
    $fields['released'] = BaseFieldDefinition::create('timestamp')->setLabel(new TranslatableMarkup('Released'));
    $fields['released_by'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Released by'))->setSetting('target_type', 'user');
    return $fields;
  }

}
