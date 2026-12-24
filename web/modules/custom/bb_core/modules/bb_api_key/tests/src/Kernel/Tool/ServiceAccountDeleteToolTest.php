<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel\Tool;

use Drupal\Core\Entity\ContentEntityStorageInterface;
use Drupal\Core\Entity\EntityReferenceSelection\SelectionInterface;
use Drupal\Tests\bb_core\Kernel\Tool\FullNameFieldTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A workspace administrator deletes service accounts through the tool.
 *
 * AccountDeletionTest covers what goes with a deleted account.
 */
#[Group('bb_api_key')]
#[RunTestsInSeparateProcesses]
final class ServiceAccountDeleteToolTest extends ProvisionerToolTestBase {

  use FullNameFieldTrait;

  /**
   * The account the tests delete.
   */
  private UserInterface $bot;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_machine');
    $this->bot = $this->serviceAccount('Doomed Bot', $this->foreignTeam);
    $this->setCurrentUser($this->lead);
  }

  /**
   * An administrator deletes active and disabled accounts; keys go with them.
   */
  public function testAdministratorDeletesActiveAndDisabledAccounts(): void {
    $disabled = $this->serviceAccount('Retired', $this->foreignTeam);
    $this->manager()->disable($disabled, $this->lead);
    self::assertNotSame([], $this->manager()->managedConsumers($this->bot));

    foreach ([$this->bot, $disabled] as $account) {
      $this->outputs($this->runTool('bakers_service_account_delete', ['account' => $account->uuid()]));
      self::assertNull($this->storage('user')->loadUnchanged($account->id()));
      self::assertSame([], $this->manager()->managedConsumers($account));
      self::assertSame([], $this->storage('og_membership')->loadByProperties(['uid' => $account->id()]));
    }
  }

  /**
   * A provisioner, a member and another workspace's administrator are refused.
   */
  public function testRefusesEveryoneElse(): void {
    $this->setCurrentUser($this->provisioner);
    $own = $this->userByUuid($this->outputs($this->runTool('bakers_service_account_create', [
      'team' => $this->ownTeam->uuid(),
      'name' => 'own-bot',
      'workspace_role' => 'guest',
      'team_role' => 'member',
    ]))['uuid']);
    $foreign = $this->account('foreign-lead');
    $this->addMembership($this->otherWorkspaceTeam()->get('workspace_id')->entity, $foreign, ['lead']);

    foreach ([$this->provisioner, $this->actor, $foreign] as $caller) {
      $this->setCurrentUser($caller);
      foreach ([$own, $this->bot] as $account) {
        self::assertFalse($this->runTool('bakers_service_account_delete', ['account' => $account->uuid()])->isSuccess(), $caller->getAccountName());
        self::assertTrue($this->storedUser($account)->isActive());
        self::assertNotSame([], $this->manager()->managedConsumers($account));
      }
    }
  }

  /**
   * The people search finds an account by its typed name, never a deleted one.
   */
  public function testPeopleSearchAndPickers(): void {
    $this->installFullNameField();
    $this->storage('user')->resetCache();
    // Memoised per request; the setup joined the account after the lead read.
    $this->container->get('bb_core.workspace_read_scope')->reset();
    $names = fn (string $text): array => array_column($this->outputs($this->runTool('bakers_user_search', ['query' => $text]))['users'], 'uuid');
    $handler = $this->container->get('plugin.manager.entity_reference_selection')->getInstance([
      'target_type' => 'user',
      'handler' => 'bb_workspace_members',
      'bb_active_workspace' => $this->workspace->id(),
    ]);
    self::assertInstanceOf(SelectionInterface::class, $handler);
    $selection = static fn (string $text): array => array_merge([], ...array_map('array_values', array_values($handler->getReferenceableEntities($text))));
    self::assertSame([$this->bot->uuid()], $names('doomed bot'));
    self::assertSame(['Doomed Bot'], array_column($this->outputs($this->runTool('bakers_user_search', ['query' => 'doomed bot']))['users'], 'display_name'));
    $lists = [
      'bakers_team_members' => ['team' => $this->foreignTeam->uuid()],
      'bakers_workspace_info' => ['workspace' => $this->workspace->uuid()],
    ];
    foreach ($lists as $tool => $input) {
      self::assertContains('Doomed Bot', array_column($this->outputs($this->runTool($tool, $input))['members'], 'display_name'), $tool);
    }
    self::assertSame(['Doomed Bot'], $selection('Doomed B'));

    $this->outputs($this->runTool('bakers_service_account_delete', ['account' => $this->bot->uuid()]));

    foreach (['Doomed', 'Unknown'] as $text) {
      self::assertSame([], $names($text));
      self::assertSame([], $selection($text));
    }
  }

  /**
   * The account as stored.
   */
  private function storedUser(UserInterface $account): UserInterface {
    $user = $this->storage('user')->loadUnchanged($account->id());
    self::assertInstanceOf(UserInterface::class, $user);
    return $user;
  }

  /**
   * An entity storage.
   */
  private function storage(string $type): ContentEntityStorageInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage($type);
    self::assertInstanceOf(ContentEntityStorageInterface::class, $storage);
    return $storage;
  }

}
