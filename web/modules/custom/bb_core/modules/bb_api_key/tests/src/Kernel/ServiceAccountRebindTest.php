<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\bb_core\Entity\BbTeamInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\og\Entity\OgMembership;
use Drupal\og\Entity\OgRole;
use Drupal\og\Og;
use Drupal\og\OgMembershipInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Rebinding a service account to another workspace, as a transfer does.
 */
#[Group('bb_core')]
#[Group('bb_api_key')]
#[RunTestsInSeparateProcesses]
final class ServiceAccountRebindTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'serialization', 'options', 'image', 'file',
    'text', 'link', 'filter', 'markdown_easy', 'field', 'state_machine', 'entity', 'og',
    'consumers', 'simple_oauth', 'views', 'island', 'bb_core', 'bb_api_key',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'og_membership', 'bb_workspace', 'bb_team', 'bb_group', 'bb_project', 'consumer', 'oauth2_token'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user', 'og', 'bb_core', 'bb_api_key', 'simple_oauth']);
    Og::addGroup('bb_workspace', 'bb_workspace');
    Og::addGroup('bb_team', 'bb_team');
    // Anonymous writes are trusted system code, as in a transfer.
    $this->setUpCurrentUser();
  }

  /**
   * Creates a workspace.
   */
  private function workspace(string $slug): BbWorkspaceInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_workspace');
    $workspace = $storage->create(['name' => $slug, 'slug' => $slug]);
    self::assertInstanceOf(BbWorkspaceInterface::class, $workspace);
    $workspace->save();
    return $workspace;
  }

  /**
   * Creates a service account of the source workspace with a contributor rank.
   */
  private function serviceAccount(BbWorkspaceInterface $source, BbTeamInterface $team): UserInterface {
    $user = $this->container->get('entity_type.manager')->getStorage('user')->create([
      'name' => 'service-bot',
      'status' => 1,
      ServiceAccountManager::MARKER_FIELD => $source->id(),
    ]);
    self::assertInstanceOf(UserInterface::class, $user);
    $user->save();
    $contributor = OgRole::load('bb_workspace-bb_workspace-contributor');
    self::assertInstanceOf(OgRole::class, $contributor);
    OgMembership::create(['type' => OgMembershipInterface::TYPE_DEFAULT])
      ->setOwner($user)->setGroup($source)->setRoles([$contributor])
      ->setState(OgMembershipInterface::STATE_ACTIVE)->save();
    OgMembership::create(['type' => OgMembershipInterface::TYPE_DEFAULT])
      ->setOwner($user)->setGroup($team)
      ->setState(OgMembershipInterface::STATE_ACTIVE)->save();
    return $user;
  }

  /**
   * Loads the user fresh from storage.
   */
  private function reload(UserInterface $user): UserInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache([$user->id()]);
    $loaded = $storage->load($user->id());
    self::assertInstanceOf(UserInterface::class, $loaded);
    return $loaded;
  }

  /**
   * The account and its workspace membership move to the target together.
   */
  public function testRebindMovesMarkerAndWorkspaceMembership(): void {
    $source = $this->workspace('source');
    $target = $this->workspace('target');
    $team = $this->container->get('entity_type.manager')->getStorage('bb_team')
      ->create(['name' => 'Bots', 'workspace_id' => $source->id()]);
    self::assertInstanceOf(BbTeamInterface::class, $team);
    $team->save();
    $user = $this->serviceAccount($source, $team);
    $manager = $this->container->get(ServiceAccountManager::class);

    $manager->rebind($user, $target);

    $user = $this->reload($user);
    $this->assertSame((int) $target->id(), $manager->workspaceId($user));
    $ids = $this->container->get('entity_type.manager')->getStorage('og_membership')->getQuery()->accessCheck(FALSE)
      ->condition('uid', $user->id())->condition('entity_type', 'bb_workspace')->execute();
    $this->assertCount(1, $ids);
    $this->assertSame('contributor', $manager->roleName($target, $user));
    $this->assertNull($manager->roleName($source, $user));
  }

  /**
   * An ordinary save still cannot change the binding.
   */
  public function testPlainSaveStillCannotChangeBinding(): void {
    $source = $this->workspace('source');
    $target = $this->workspace('target');
    $team = $this->container->get('entity_type.manager')->getStorage('bb_team')
      ->create(['name' => 'Bots', 'workspace_id' => $source->id()]);
    self::assertInstanceOf(BbTeamInterface::class, $team);
    $team->save();
    $user = $this->reload($this->serviceAccount($source, $team));

    $user->set(ServiceAccountManager::MARKER_FIELD, $target->id());
    $this->expectException(EntityStorageException::class);
    $this->expectExceptionMessage('cannot be changed once set');
    $user->save();
  }

}
