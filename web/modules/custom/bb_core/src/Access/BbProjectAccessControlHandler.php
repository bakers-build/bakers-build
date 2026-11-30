<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\user\EntityOwnerInterface;

/**
 * Granular per-operation access for bb_project; admin_permission bypasses.
 */
final class BbProjectAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    // Admin-permission bypass (administer bakers) and core forbidden results
    // (e.g. delete on a new/unsaved entity) are handled by the parent.
    $parent = parent::checkAccess($entity, $operation, $account);
    if (!$parent->isNeutral()) {
      return $parent;
    }
    if ($entity instanceof BbProjectInterface && $entity->isPrivateFrom($account)) {
      // Wins over every grant, the fence's workspace-owner delete included.
      return AccessResult::forbidden("A private project is only its creator's.")
        ->cachePerUser()->addCacheableDependency($entity);
    }
    if ($operation === 'delete') {
      // A workspace lead deletes any project, others their own; the
      // workspace owner's delete is added by BbRankEntityFence.
      return AccessResult::allowedIfHasPermission($account, 'delete any bb_project')
        ->orIf($this->ownerResult($entity, 'delete own bb_project', $account));
    }
    if ($operation === 'update') {
      return AccessResult::allowedIfHasPermission($account, 'edit bb_project')
        ->orIf($this->ownerResult($entity, 'update own bb_project', $account));
    }
    return $operation === 'view' ? AccessResult::allowedIfHasPermission($account, 'view bb_project') : $parent;
  }

  /**
   * {@inheritdoc}
   *
   * An owner editing through `update own bb_project` cannot change a saved
   * project's teams, or removing their own team would lock them out; only an
   * `edit bb_project` holder moves them. The owner of a private project (no
   * team) may share it, as nobody else can. Group and owner are already
   * server-maintained on saved rows (AccessFenceHooks::SAVED_ROW_EDITABLE).
   */
  protected function checkFieldAccess($operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    $result = parent::checkFieldAccess($operation, $field_definition, $account, $items);
    $project = $items?->getEntity();
    if ($operation === 'edit' && $field_definition->getName() === 'teams' && $project !== NULL && !$project->isNew()) {
      $own_private = $project instanceof BbProjectInterface && $project->isPrivate() && !$project->isPrivateFrom($account);
      return AccessResult::forbiddenIf(
        !$own_private && !$account->hasPermission('administer bakers') && !$account->hasPermission('edit bb_project'),
        'Only a project editor changes its teams.',
      )->cachePerPermissions()->cachePerUser()->addCacheableDependency($project)->orIf($result);
    }
    return $result;
  }

  /**
   * Allows an `<operation> own` permission on the account's own project.
   */
  private function ownerResult(EntityInterface $entity, string $permission, AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIf(
      $account->hasPermission($permission)
        && $entity instanceof EntityOwnerInterface
        && (int) $entity->getOwnerId() === (int) $account->id(),
    )->cachePerPermissions()->cachePerUser()->addCacheableDependency($entity);
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    // Honor the admin_permission bypass here too (core does not auto-bypass it
    // for create): `administer bakers` OR the granular `create bb_project`.
    return AccessResult::allowedIfHasPermissions($account, ['administer bakers', 'create bb_project'], 'OR');
  }

}
