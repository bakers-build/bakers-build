<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityHandlerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\entity\EntityAccessControlHandler;
use Drupal\bb_core\Entity\BbConductorInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Allows conductor accounts to manage their own registration.
 */
final class BbConductorAccessControlHandler extends EntityAccessControlHandler implements EntityHandlerInterface {

  /**
   * Constructs a BbConductorAccessControlHandler.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The entity type definition.
   * @param \Drupal\bb_core\Access\MachineVisibilityInterface $visibility
   *   Says who administers a service account's runners.
   */
  public function __construct(
    EntityTypeInterface $entity_type,
    protected readonly MachineVisibilityInterface $visibility,
  ) {
    parent::__construct($entity_type);
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    return new static($entity_type, $container->get('bb_core.machine_visibility'));
  }

  /**
   * Grants view and update access to the conductor who owns the entity.
   *
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    if ($operation === 'disable' && $entity instanceof BbConductorInterface) {
      return $this->disableAccess($entity, $account);
    }
    $result = parent::checkAccess($entity, $operation, $account);
    if (in_array($operation, ['view', 'update'], TRUE)
      && !$result->isAllowed()
      && $account->hasPermission('register bakers conductor')
      && $entity instanceof BbConductorInterface
      && $entity->isOwnedBy($account)) {
      return AccessResult::allowed()
        ->cachePerUser()
        ->addCacheableDependency($entity);
    }
    return $result;
  }

  /**
   * Who may update a conductor, and the admins of a bot owner's workspace.
   *
   * An operation of its own, because update also opens the label and the
   * states, over JSON:API too.
   */
  private function disableAccess(BbConductorInterface $conductor, AccountInterface $account): AccessResultInterface {
    $update = $this->checkAccess($conductor, 'update', $account);
    if ($update->isAllowed()) {
      return $update;
    }
    return AccessResult::allowedIf(
      $account->hasPermission('register bakers conductor') && $this->visibility->isAdminOf($conductor, $account),
    )
      ->cachePerUser()
      ->cachePerPermissions()
      ->addCacheTags(['og_membership_list', 'user:' . (int) $conductor->get('owner_user_id')->target_id])
      ->addCacheableDependency($conductor);
  }

  /**
   * {@inheritdoc}
   *
   * The parent hides unpublished rows; a disabled conductor stays visible.
   */
  protected function checkEntityOwnerPermissions(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    return $operation === 'view'
      ? $this->checkEntityPermissions($entity, $operation, $account)
      : parent::checkEntityOwnerPermissions($entity, $operation, $account);
  }

  /**
   * Grants create access to accounts with the conductor registration right.
   *
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    $result = parent::checkCreateAccess($account, $context, $entity_bundle);
    if (!$result->isAllowed() && $account->hasPermission('register bakers conductor')) {
      return AccessResult::allowed()->cachePerPermissions();
    }
    return $result;
  }

}
