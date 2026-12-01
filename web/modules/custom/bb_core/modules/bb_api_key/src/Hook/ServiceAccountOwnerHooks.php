<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\UserInterface;

/**
 * Keeps service accounts from owning a workspace.
 *
 * A workspace owner would get full access if `group_manager_full_access` were
 * on, so this fails closed however the owner write is reached. Teams are
 * exempt: a service account with the contributor rank creates and owns them.
 */
final class ServiceAccountOwnerHooks {

  public function __construct(
    private readonly ServiceAccountManager $serviceAccountManager,
  ) {}

  /**
   * Implements hook_entity_presave().
   */
  #[Hook('entity_presave')]
  public function entityPresave(EntityInterface $entity): void {
    if ($entity->getEntityTypeId() !== 'bb_workspace' || !$entity instanceof EntityOwnerInterface) {
      return;
    }
    $owner = $entity->getOwner();
    if ($owner instanceof UserInterface && $this->serviceAccountManager->isServiceAccount($owner)) {
      throw new EntityStorageException('A service account cannot own a workspace.');
    }
  }

}
