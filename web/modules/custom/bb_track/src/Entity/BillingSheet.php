<?php

declare(strict_types=1);

namespace Drupal\bb_track\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItem;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_track\Access\BillingSheetAccess;
use Drupal\bb_track\Access\BillingSheetQueryAccessHandler;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;

/**
 * A billing sheet: the recorded time of one account and period, billed once.
 */
#[ContentEntityType(
  id: 'bb_track_billing_sheet',
  label: new TranslatableMarkup('Billing sheet'),
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'label' => 'number', 'owner' => 'owner_user_id'],
  label_count: ['singular' => '@count billing sheet', 'plural' => '@count billing sheets'],
  handlers: [
    'access' => BillingSheetAccess::class,
    'query_access' => BillingSheetQueryAccessHandler::class,
  ],
  base_table: 'bb_track_billing_sheet',
  links: ['canonical' => '/_workspace/{bb_workspace}/billing-sheets/{bb_track_billing_sheet}'],
)]
final class BillingSheet extends ContentEntityBase implements EntityOwnerInterface {

  use EntityOwnerTrait;

  /**
   * {@inheritdoc}
   */
  protected function urlRouteParameters($rel) {
    $parameters = parent::urlRouteParameters($rel);
    if ($rel === 'canonical') {
      $parameters['bb_track_billing_sheet'] = $this->uuid();
      $workspace = $this->get('workspace_id')->entity;
      $parameters['bb_workspace'] = $workspace instanceof BbWorkspaceInterface ? $workspace->get('slug')->value : NULL;
    }
    return $parameters;
  }

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['workspace_id'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Workspace'))->setRequired(TRUE)->setSetting('target_type', 'bb_workspace');
    $fields['account_id'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Billing account'))->setRequired(TRUE)->setSetting('target_type', 'bb_track_account');
    $fields['number'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Number'))->setRequired(TRUE)->setSetting('max_length', 32);
    $fields['sequence'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Sequence'))->setRequired(TRUE);
    $fields['period_from'] = BaseFieldDefinition::create('datetime')
      ->setLabel(new TranslatableMarkup('Period start'))->setRequired(TRUE)
      ->setSetting('datetime_type', DateTimeItem::DATETIME_TYPE_DATE);
    $fields['period_to'] = BaseFieldDefinition::create('datetime')
      ->setLabel(new TranslatableMarkup('Period end'))->setRequired(TRUE)
      ->setSetting('datetime_type', DateTimeItem::DATETIME_TYPE_DATE);
    $fields['state'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('State'))->setRequired(TRUE)
      ->setSetting('allowed_values', ['draft' => 'Draft', 'billed' => 'Billed', 'voided' => 'Voided'])
      ->setDefaultValue('draft');
    $fields['external_reference'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('External reference'))->setSetting('max_length', 255);
    $fields['note'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Note'))->addPropertyConstraints('value', ['Length' => ['max' => 2000]]);
    $fields['created'] = BaseFieldDefinition::create('created')->setLabel(new TranslatableMarkup('Created'));
    $fields['owner_user_id'] = static::ownerBaseFieldDefinitions($entity_type)['owner_user_id']
      ->setRequired(TRUE)->setReadOnly(TRUE);
    $fields['billed'] = BaseFieldDefinition::create('timestamp')->setLabel(new TranslatableMarkup('Billed'));
    $fields['billed_by'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Billed by'))->setSetting('target_type', 'user');
    // AccountFees::takenKeys() reads them; a voided sheet frees its fees.
    $fields['fees'] = BaseFieldDefinition::create('string')->setLabel(new TranslatableMarkup('Fees'))
      ->setDescription(new TranslatableMarkup('single, milestone:<uuid> or month:YYYY-MM.'))
      ->setSetting('max_length', 64)->setCardinality(BaseFieldDefinition::CARDINALITY_UNLIMITED);
    // JSON of the complete read payload, written on bill.
    $fields['snapshot'] = BaseFieldDefinition::create('string_long')->setLabel(new TranslatableMarkup('Snapshot'));
    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public static function preDelete(EntityStorageInterface $storage, array $entities): void {
    throw new \DomainException('Billing sheets are retained.');
  }

}
