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
 * owns or a workspace lead granted it. That is a grant, not a permission, so
 * the rank fence keeps it and no workspace-lead right comes with it. Create
 * has no entity yet, so it opens to a provisioner managing any group; the
 * create fence
 * (::grantsAnchor()) then admits only a webhook on one of those groups.
 */
final class BbWebhookAccessControlHandler extends EntityAccessControlHandler implements EntityHandlerInterface, BbAnchorGrantInterface {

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
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return parent::checkCreateAccess($account, $context, $entity_bundle)->orIf(
      AccessResult::allowedIf($this->provisioner->webhookGroupIds($account) !== [])
        ->cachePerUser()
        ->addCacheTags(['bb_group_list']),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function checkFieldAccess($operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    if ($operation === 'view' && $field_definition->getName() === 'secret') {
      return AccessResult::forbidden('The webhook secret is write-only.');
    }
    return parent::checkFieldAccess($operation, $field_definition, $account, $items);
  }

  /**
   * {@inheritdoc}
   */
  public function grantsAnchor(EntityInterface $entity, string $field, AccountInterface $account): bool {
    return $field === 'workspace_id' && $this->ownGroupGrant($entity, $account)->isAllowed();
  }

  /**
   * Allowed for a webhook on a group the provisioner owns or was granted.
   *
   * BbWebhook::validateScope() keeps a group webhook free of a project.
   */
  private function ownGroupGrant(EntityInterface $webhook, AccountInterface $account): AccessResultInterface {
    $group = $webhook instanceof BbWebhookInterface ? $webhook->get('group_id')->entity : NULL;
    if (!$webhook instanceof BbWebhookInterface || !$group instanceof BbGroupInterface) {
      return AccessResult::neutral()->addCacheableDependency($webhook);
    }
    return AccessResult::allowedIf(
      // Binds the anchored workspace_id to the group's before validation runs.
      (int) $webhook->get('workspace_id')->target_id === (int) $group->get('workspace_id')->target_id
      && $this->provisioner->managesGroupWebhooks($account, $group)
    )->cachePerUser()->addCacheableDependency($webhook)->addCacheableDependency($group);
  }

}
