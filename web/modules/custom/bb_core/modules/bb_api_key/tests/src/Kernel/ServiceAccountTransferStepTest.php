<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel;

use Drupal\Core\Cache\Cache;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_core\Kernel\Workspace\WorkspaceTransferFixtureTrait;
use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A workspace transfer rebinds the source's service accounts.
 */
#[Group('bb_api_key')]
#[RunTestsInSeparateProcesses]
final class ServiceAccountTransferStepTest extends KernelTestBase {

  use WorkspaceTransferFixtureTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'field', 'filter', 'og', 'serialization', 'markdown_easy',
    'consumers', 'simple_oauth', 'views', 'island', 'bb_core', 'bb_api_key',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installTransferFixture(['consumer', 'oauth2_token']);
  }

  /**
   * The account is bound to the target and still reaches its project.
   */
  public function testServiceAccountIsReboundAndSeesItsProject(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $team = $this->make('bb_team', ['name' => 'Bots', 'workspace_id' => $source->id()]);
    $group = $this->make('bb_group', ['name' => 'Clients', 'workspace_id' => $source->id()]);
    $project = $this->make('bb_project', ['name' => 'Shop', 'group_id' => $group->id(), 'teams' => [$team->id()]]);
    $account = $this->make('user', [
      'name' => 'service-bot',
      'status' => 1,
      ServiceAccountManager::MARKER_FIELD => $source->id(),
    ]);
    self::assertInstanceOf(UserInterface::class, $account);
    $this->addMembership($source, $account, ['contributor']);
    $this->addMembership($team, $account);

    $this->assertStringContainsString('service-bot', implode(' ', $this->transfer()->preview($source, $target, $this->owner)->warnings()));
    $this->transfer()->transfer($source, $target, $this->owner);

    $manager = $this->container->get(ServiceAccountManager::class);
    $account = $this->reload('user', $account->id());
    self::assertInstanceOf(UserInterface::class, $account);
    $this->assertSame((int) $target->id(), $manager->workspaceId($account));
    $this->assertSame('contributor', $manager->roleName($target, $account));
    $scope = $this->container->get('bb_core.workspace_read_scope');
    $scope->reset();
    Cache::invalidateTags(['og_membership_list']);
    $this->assertContains((int) $project->id(), array_map('intval', $scope->projectIds($account)));
    $this->assertContains((int) $target->id(), array_map('intval', $scope->workspaceIds($account)));
  }

}
