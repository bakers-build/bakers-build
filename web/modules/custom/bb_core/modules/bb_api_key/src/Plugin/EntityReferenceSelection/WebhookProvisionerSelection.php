<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Plugin\EntityReferenceSelection;

use Drupal\Core\Entity\Attribute\EntityReferenceSelection;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\bb_api_key\ServiceAccountProvisioner;
use Drupal\bb_core\Entity\BbGroupInterface;
use Drupal\user\Plugin\EntityReferenceSelection\UserSelection;

/**
 * Offers the active provisioners bound to the referencing group's workspace.
 *
 * The widget lists them and ValidReference refuses any other account on every
 * write path, JSON:API included. No group workspace means nobody.
 */
#[EntityReferenceSelection(
  id: 'bb_webhook_provisioner',
  label: new TranslatableMarkup('Provisioners of the group\'s workspace'),
  entity_types: ['user'],
  group: 'bb_webhook_provisioner',
  weight: 0,
)]
final class WebhookProvisionerSelection extends UserSelection {

  /**
   * {@inheritdoc}
   */
  protected function buildEntityQuery($match = NULL, $match_operator = 'CONTAINS') {
    $query = parent::buildEntityQuery($match, $match_operator);
    $group = $this->getConfiguration()['entity'] ?? NULL;
    $workspace_id = $group instanceof BbGroupInterface ? $group->get('workspace_id')->target_id : NULL;
    return $query
      ->condition(ServiceAccountManager::MARKER_FIELD, $workspace_id ?? -1)
      ->condition(ServiceAccountProvisioner::PROVISIONER_FIELD, 1)
      ->condition('status', 1);
  }

}
