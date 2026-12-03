<?php

declare(strict_types=1);

namespace Drupal\bb_webhook\Access;

use Drupal\bb_api_key\ServiceAccountProvisioner;
use Drupal\bb_core\Access\BbAnchorGrantInterface;
use Drupal\bb_core\Entity\BbGroupInterface;
use Drupal\bb_webhook\Entity\BbWebhookInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityHandlerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\entity\EntityAccessControlHandler;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Webhook access: the permissions, fenced to the own workspace by bb_core.
 *
 * The secret is write-only: nobody views it through field access, editing it
 * follows the webhook's update access. The add form shows it once.
 *
 * A provisioner service account also manages the webhooks of the groups it
 * owns. That is an ownership grant, not a permission, so the rank fence keeps
 * it and no workspace-lead right comes with it.
 */
final class BbWebhookAccessControlHandler extends EntityAccessControlHandler implements EntityHandlerInterface, BbAnchorGrantInterface {

  /**
   * The scope fields a provisioner may set only to one of its own groups.
   */
  private const SCOPE_FIELDS = ['workspace_id', 'project_id', 'group_id'];

  /**
   * Constructs a BbWebhookAccessControlHandler.
   */
  public function __construct(
    EntityTypeInterface $entity_type,
    protected readonly ServiceAccountProvisioner $provisioner,
  ) {
    parent::__construct($entity_type);
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    return new static($entity_type, $container->get(ServiceAccountProvisioner::class));
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    $result = parent::checkAccess($entity, $operation, $account);
    if (!in_array($operation, ['view', 'update', 'delete'], TRUE)) {
      return $result;
    }
    return $result->orIf($this->ownGroupGrant($entity, $account));
  }

  /**
   * {@inheritdoc}
   */
  protected function checkFieldAccess($operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    if ($operation === 'view' && $field_definition->getName() === 'secret') {
      return AccessResult::forbidden('The webhook secret is write-only.');
    }
    // JSON:API checks submitted fields before validation, so this answers a
    // provisioner's POST outside its own groups with 403.
    $webhook = $items?->getEntity();
    if ($operation === 'edit' && $webhook !== NULL && $webhook->isNew()
      && in_array($field_definition->getName(), self::SCOPE_FIELDS, TRUE)
      && $this->provisioner->isActiveProvisioner($account)
      && !$this->ownGroupGrant($webhook, $account)->isAllowed()) {
      return AccessResult::forbidden('A provisioner adds webhooks only to groups it owns.')->cachePerUser();
    }
    return parent::checkFieldAccess($operation, $field_definition, $account, $items);
  }

  /**
   * {@inheritdoc}
   */
  public function grantsAnchor(EntityInterface $entity, string $field, EntityInterface $target, AccountInterface $account): bool {
    return $field === 'workspace_id' && $this->ownGroupGrant($entity, $account)->isAllowed();
  }

  /**
   * Allowed for a group-scoped webhook on a group the provisioner owns.
   */
  private function ownGroupGrant(EntityInterface $webhook, AccountInterface $account): AccessResultInterface {
    $group = $webhook instanceof BbWebhookInterface ? $webhook->get('group_id')->entity : NULL;
    if (!$webhook instanceof BbWebhookInterface || !$group instanceof BbGroupInterface) {
      return AccessResult::neutral()->addCacheableDependency($webhook);
    }
    return AccessResult::allowedIf(
      $webhook->get('project_id')->isEmpty()
      && (int) $webhook->get('workspace_id')->target_id === (int) $group->get('workspace_id')->target_id
      && $this->provisioner->ownsGroup($account, $group)
    )->cachePerUser()->addCacheableDependency($webhook)->addCacheableDependency($group);
  }

}
