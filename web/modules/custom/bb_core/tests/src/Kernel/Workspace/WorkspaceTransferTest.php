<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Workspace;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_core\Kernel\OgScopeFixtureTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Workspace\Transfer\WorkspaceTransfer;
use Drupal\bb_core\Workspace\Transfer\WorkspaceTransferRefused;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Transferring a workspace into another one the actor owns.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class WorkspaceTransferTest extends KernelTestBase {

  use UserCreationTrait;
  use OgScopeFixtureTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'field', 'filter', 'og', 'bb_core',
  ];

  /**
   * The owner of both workspaces.
   */
  private UserInterface $owner;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_workspace', 'bb_team', 'bb_group', 'bb_project',
      'bb_invite', 'bb_ticket', 'bb_ticket_template', 'bb_term', 'bb_profile',
      'bb_conductor', 'bb_machine', 'bb_environment', 'bb_comment', 'bb_run',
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
   * A workspace as provisioning leaves it, owned by the given account.
   */
  private function provision(string $name, ?UserInterface $owner = NULL): BbWorkspaceInterface {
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
  private function make(string $type, array $values): ContentEntityInterface {
    $entity = $this->container->get('entity_type.manager')->getStorage($type)->create($values);
    assert($entity instanceof ContentEntityInterface);
    $entity->save();
    return $entity;
  }

  /**
   * The transfer service.
   */
  private function transfer(): WorkspaceTransfer {
    $service = $this->container->get('bb_core.workspace_transfer');
    self::assertInstanceOf(WorkspaceTransfer::class, $service);
    return $service;
  }

  /**
   * Runs a transfer that must be refused and returns the refusal message.
   */
  private function refusal(BbWorkspaceInterface $source, BbWorkspaceInterface $target, UserInterface $actor): string {
    try {
      $this->transfer()->transfer($source, $target, $actor);
    }
    catch (WorkspaceTransferRefused $refused) {
      return $refused->getMessage();
    }
    self::fail('The transfer was not refused.');
  }

  /**
   * A workspace cannot be transferred into itself.
   */
  public function testRefusesSameWorkspace(): void {
    $source = $this->provision('Source');
    $this->assertNotSame([], $this->transfer()->preview($source, $source, $this->owner)->refusals());
    $this->assertStringContainsString('into itself', $this->refusal($source, $source, $this->owner));
  }

  /**
   * The actor must own both workspaces.
   */
  public function testRefusesNonOwnerOfEither(): void {
    $other = $this->createUser([], 'other');
    self::assertInstanceOf(UserInterface::class, $other);
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $foreign = $this->provision('Foreign', $other);

    $this->assertStringContainsString('own both', $this->refusal($source, $foreign, $this->owner));
    $this->assertStringContainsString('own both', $this->refusal($foreign, $target, $this->owner));
    $this->assertStringContainsString('own both', $this->refusal($source, $target, $other));
  }

  /**
   * A project name already in the target refuses and is named.
   */
  public function testRefusesProjectNameInTarget(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $sourceGroup = $this->make('bb_group', ['name' => 'Clients', 'workspace_id' => $source->id()]);
    $targetGroup = $this->make('bb_group', ['name' => 'Internal', 'workspace_id' => $target->id()]);
    $this->make('bb_project', ['name' => 'Shop', 'group_id' => $sourceGroup->id()]);
    $this->make('bb_project', ['name' => 'shop', 'group_id' => $targetGroup->id()]);

    $this->assertStringContainsString('Shop', $this->refusal($source, $target, $this->owner));
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_group');
    $storage->resetCache();
    $this->assertSame((int) $source->id(), (int) $storage->load($sourceGroup->id())?->get('workspace_id')->target_id);
  }

}
