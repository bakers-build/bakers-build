<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Workspace;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Tests\bb_core\Kernel\OgScopeFixtureTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Workspace\Transfer\WorkspaceTransfer;
use Drupal\user\UserInterface;

/**
 * Two owned workspaces and the transfer service, for transfer step tests.
 */
trait WorkspaceTransferFixtureTrait {

  use UserCreationTrait;
  use OgScopeFixtureTrait;

  /**
   * The owner of both workspaces.
   */
  protected UserInterface $owner;

  /**
   * Installs the bb_core schemas a transfer reads and signs in an owner.
   *
   * @param list<string> $types
   *   Further entity types to install.
   */
  protected function installTransferFixture(array $types = []): void {
    foreach ([
      'user', 'og_membership', 'bb_workspace', 'bb_team', 'bb_group', 'bb_project',
      'bb_invite', 'bb_ticket', 'bb_ticket_template', 'bb_term', 'bb_profile',
      'bb_conductor', 'bb_machine', 'bb_environment', 'bb_comment', 'bb_run',
      'file',
      ...$types,
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user']);
    $this->installOgScopeFixture();
    // Uid 1 bypasses every access check, so it is never an actor here.
    $this->createUser([], 'uid1-dummy');
    $owner = $this->createUser([], 'owner');
    self::assertInstanceOf(UserInterface::class, $owner);
    $this->owner = $owner;
    $this->setCurrentUser($owner);
  }

  /**
   * Creates an account.
   *
   * @param string $name
   *   The account name.
   * @param list<string> $permissions
   *   Site permissions.
   */
  protected function account(string $name, array $permissions = []): UserInterface {
    $account = $this->createUser($permissions, $name);
    self::assertInstanceOf(UserInterface::class, $account);
    return $account;
  }

  /**
   * A workspace as provisioning leaves it, owned by the given account.
   */
  protected function provision(string $name, ?UserInterface $owner = NULL): BbWorkspaceInterface {
    $owner ??= $this->owner;
    // Provisioning runs as its owner, as the create form does.
    $this->setCurrentUser($owner);
    try {
      return $this->container->get('bb_core.workspace_provisioner')->provision($name, $owner, $name . ' crew');
    }
    finally {
      $this->setCurrentUser($this->owner);
    }
  }

  /**
   * Creates and saves an entity.
   *
   * @param string $type
   *   The entity type ID.
   * @param array<string, mixed> $values
   *   The field values.
   */
  protected function make(string $type, array $values): ContentEntityInterface {
    $entity = $this->container->get('entity_type.manager')->getStorage($type)->create($values);
    assert($entity instanceof ContentEntityInterface);
    $entity->save();
    return $entity;
  }

  /**
   * The transfer service.
   */
  protected function transfer(): WorkspaceTransfer {
    $service = $this->container->get('bb_core.workspace_transfer');
    self::assertInstanceOf(WorkspaceTransfer::class, $service);
    return $service;
  }

  /**
   * Loads an entity fresh from storage, or NULL once it is gone.
   */
  protected function reloadOrNull(string $type, int|string $id): ?ContentEntityInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage($type);
    $storage->resetCache([$id]);
    $entity = $storage->load($id);
    assert($entity === NULL || $entity instanceof ContentEntityInterface);
    return $entity;
  }

  /**
   * Loads an entity fresh from storage.
   */
  protected function reload(string $type, int|string $id): ContentEntityInterface {
    $entity = $this->reloadOrNull($type, $id);
    self::assertNotNull($entity, "$type $id exists");
    return $entity;
  }

  /**
   * The workspace id an entity's workspace_id holds, read fresh.
   */
  protected function workspaceOf(ContentEntityInterface $entity): int {
    return (int) $this->reload($entity->getEntityTypeId(), $entity->id())->get('workspace_id')->target_id;
  }

}
