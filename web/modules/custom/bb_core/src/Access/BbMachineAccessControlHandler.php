<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityHandlerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\entity\EntityAccessControlHandler;
use Drupal\bb_core\Entity\BbMachineInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Gates machine view, update and delete on the owning account, not a rank.
 *
 * `view bb_machine` is still an OG listing permission (the Views page). Layer A
 * unions that grant into `hasPermission()`, so the stock entity handler would
 * treat every ranked human as able to view every machine. Owner view/update,
 * view by the developers of a bot owner's teams and the admins of its workspace
 * (MachineVisibility), and site-wide `view bb_machine` for agent identities,
 * are the product rules; OG-unioned view/update-any must not become them.
 */
final class BbMachineAccessControlHandler extends EntityAccessControlHandler implements EntityHandlerInterface {

  /**
   * Constructs a BbMachineAccessControlHandler.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The entity type definition.
   * @param \Drupal\bb_core\Access\BbRankCapabilityInterface $capability
   *   Distinguishes a Drupal-role / OAuth grant from an OG-unioned one.
   * @param \Drupal\bb_core\Access\MachineVisibilityInterface $visibility
   *   Per-machine viewers: owner, and a bot owner's team developers.
   */
  public function __construct(
    EntityTypeInterface $entity_type,
    protected readonly BbRankCapabilityInterface $capability,
    protected readonly MachineVisibilityInterface $visibility,
  ) {
    parent::__construct($entity_type);
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    return new static(
      $entity_type,
      $container->get('bb_core.rank_capability'),
      $container->get('bb_core.machine_visibility'),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    // Who updates a machine also enables and disables it: its owner, and an
    // admin of the workspace of a bot owner.
    if ($operation === 'disable') {
      return $this->checkAccess($entity, 'update', $account);
    }
    if (!in_array($operation, ['view', 'update', 'delete'], TRUE)) {
      return parent::checkAccess($entity, $operation, $account);
    }

    $admin = $this->entityType->getAdminPermission();
    if (is_string($admin) && $admin !== '' && $account->hasPermission($admin)) {
      return AccessResult::allowed()
        ->cachePerPermissions()
        ->addCacheableDependency($entity);
    }

    $owner = $this->ownerAccess($entity, $operation, $account);
    if ($owner !== NULL) {
      return $owner;
    }

    if ($operation === 'view'
      && $this->capability->hasSiteWidePermission($account, 'view bb_machine')) {
      return AccessResult::allowed()
        ->cachePerPermissions()
        ->addCacheableDependency($entity);
    }

    return $this->teamAccess($entity, $operation, $account);
  }

  /**
   * What others may do on a bot's machine; forbidden otherwise.
   *
   * The developers of its teams and the admins of its workspace view it. An
   * admin gets update for the SSH user alone: checkFieldAccess() closes every
   * other field.
   * Team seats and ranks decide it, so both results carry the membership
   * list tag and the owner, whose bot marker the rule reads.
   */
  private function teamAccess(EntityInterface $entity, string $operation, AccountInterface $account): AccessResultInterface {
    $tags = ['og_membership_list'];
    $allowed = FALSE;
    if ($entity instanceof BbMachineInterface) {
      $owner_id = $entity->get('owner_user_id')->target_id;
      if ($owner_id !== NULL) {
        $tags[] = 'user:' . $owner_id;
      }
      $allowed = match ($operation) {
        'view' => $this->visibility->canView($entity, $account),
        'update' => $account->hasPermission('update own bb_machine') && $this->visibility->maySetSshUser($entity, $account),
        default => FALSE,
      };
    }
    $result = $allowed ? AccessResult::allowed() : AccessResult::forbidden();
    return $result
      ->cachePerUser()
      ->cachePerPermissions()
      ->addCacheTags($tags)
      ->addCacheableDependency($entity);
  }

  /**
   * Owner view is by account; update and delete need the own-machine grant.
   *
   * A user-bound token without `update own bb_machine` must 403, while a
   * cookie session whose rank carries that permission may edit.
   */
  private function ownerAccess(EntityInterface $entity, string $operation, AccountInterface $account): ?AccessResultInterface {
    $is_owner = $entity instanceof BbMachineInterface
      && (int) $account->id() !== 0
      && (int) $entity->get('owner_user_id')->target_id === (int) $account->id();
    if (!$is_owner) {
      return NULL;
    }
    if ($operation === 'view') {
      return AccessResult::allowed()
        ->cachePerUser()
        ->addCacheableDependency($entity);
    }
    if (in_array($operation, ['update', 'delete'], TRUE) && $account->hasPermission($operation . ' own bb_machine')) {
      return AccessResult::allowed()
        ->cachePerUser()
        ->cachePerPermissions()
        ->addCacheableDependency($entity);
    }
    return NULL;
  }

  /**
   * Host key is frozen after save; the SSH user has its own rule.
   *
   * Host key is settable while the machine is new (admin add, registrar
   * create) and frozen afterwards, the same shape as ticket `branch_name`.
   * Only the owner and instance admins edit the other fields of a saved
   * machine, because a workspace admin has update access for the SSH user.
   * Current load, owner, created and changed stay on the saved-row
   * allowlist: ordinary editors cannot write them, instance admins can.
   * JSON:API PATCH consults field access alone; server-side saves are
   * unaffected. The address fields are closed to everyone, new rows and
   * instance admins included.
   *
   * {@inheritdoc}
   */
  protected function checkFieldAccess($operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    if ($operation === 'edit' && in_array($field_definition->getName(), ['connection_url', 'direct_url', 'vpn_joined'], TRUE)) {
      return AccessResult::forbidden('Only the runner reports the address of its machine.');
    }
    $machine = $items?->getEntity();
    if ($operation !== 'edit' || !$machine instanceof BbMachineInterface) {
      return parent::checkFieldAccess($operation, $field_definition, $account, $items);
    }
    return $this->machineFieldAccess($machine, $field_definition, $account, $items);
  }

  /**
   * Who edits a field of one machine.
   */
  private function machineFieldAccess(BbMachineInterface $machine, FieldDefinitionInterface $field_definition, AccountInterface $account, FieldItemListInterface $items): AccessResultInterface {
    if ($field_definition->getName() === 'ssh_user') {
      return $this->sshUserAccess($machine, $account);
    }
    if ($machine->isNew()) {
      return parent::checkFieldAccess('edit', $field_definition, $account, $items);
    }
    if ($field_definition->getName() === 'host_key') {
      return AccessResult::forbidden('The host key is frozen once the machine exists.')
        ->addCacheableDependency($machine);
    }
    if ((int) $machine->get('owner_user_id')->target_id === (int) $account->id() || $this->capability->isInstanceAdmin($account)) {
      return parent::checkFieldAccess('edit', $field_definition, $account, $items);
    }
    return AccessResult::forbidden('Only the owner may change this field.')
      ->cachePerUser()
      ->cachePerPermissions()
      ->addCacheableDependency($machine);
  }

  /**
   * MachineVisibility::maySetSshUser() alone decides, instance admins included.
   */
  private function sshUserAccess(BbMachineInterface $machine, AccountInterface $account): AccessResultInterface {
    $result = $this->visibility->maySetSshUser($machine, $account)
      ? AccessResult::allowed()
      : AccessResult::forbidden("Only the owner of a person's machine, or a workspace admin for a service account's machine, may change the SSH user.");
    return $result
      ->cachePerUser()
      ->addCacheTags(['og_membership_list', 'user:' . (int) $machine->get('owner_user_id')->target_id])
      ->addCacheableDependency($machine);
  }

}
