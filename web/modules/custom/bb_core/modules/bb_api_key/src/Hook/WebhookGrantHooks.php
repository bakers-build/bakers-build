<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_api_key\ServiceAccountProvisioner;
use Drupal\bb_core\Entity\BbGroupInterface;

/**
 * The per-group grant letting provisioners manage that group's webhooks.
 *
 * Only a workspace lead (workspace `update`) edits it; its selection handler
 * admits only active provisioners bound to the group's workspace.
 */
final class WebhookGrantHooks {

  /**
   * Implements hook_entity_base_field_info().
   *
   * @return array<string, \Drupal\Core\Field\BaseFieldDefinition>
   *   The base field definitions this hook adds.
   */
  #[Hook('entity_base_field_info')]
  public function entityBaseFieldInfo(EntityTypeInterface $entity_type): array {
    if ($entity_type->id() !== 'bb_group') {
      return [];
    }
    $fields[ServiceAccountProvisioner::WEBHOOK_GRANT_FIELD] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Webhook provisioners'))
      ->setDescription(new TranslatableMarkup('Provisioner service accounts that may manage the webhooks of this group.'))
      ->setSetting('target_type', 'user')
      ->setSetting('handler', 'bb_webhook_provisioner')
      ->setCardinality(FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED)
      ->setTranslatable(FALSE)
      ->setRevisionable(FALSE)
      ->setDisplayOptions('form', ['type' => 'options_buttons', 'weight' => 3])
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', FALSE);
    return $fields;
  }

  /**
   * Implements hook_entity_field_access().
   */
  #[Hook('entity_field_access')]
  public function entityFieldAccess(string $operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    if ($operation !== 'edit' || $field_definition->getTargetEntityTypeId() !== 'bb_group' || $field_definition->getName() !== ServiceAccountProvisioner::WEBHOOK_GRANT_FIELD) {
      return AccessResult::neutral();
    }
    $group = $items?->getEntity();
    $workspace = $group instanceof BbGroupInterface ? $group->getWorkspace() : NULL;
    if ($workspace === NULL) {
      return AccessResult::forbidden('A webhook grant needs the group\'s workspace.')->addCacheableDependency($group);
    }
    return AccessResult::forbiddenIf(!$workspace->access('update', $account), 'Only a workspace lead grants webhook rights.')
      ->cachePerUser()
      ->addCacheableDependency($workspace);
  }

}
