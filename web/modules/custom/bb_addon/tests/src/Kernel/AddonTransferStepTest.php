<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_addon\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_core\Kernel\Workspace\WorkspaceTransferFixtureTrait;
use Drupal\bb_addon\AddonRepository;
use Drupal\bb_core\Entity\BbConductorInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A workspace transfer keeps every conductor's addons resolvable.
 */
#[Group('bb_addon')]
#[RunTestsInSeparateProcesses]
final class AddonTransferStepTest extends KernelTestBase {

  use AddonFixtureTrait;
  use WorkspaceTransferFixtureTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'field', 'filter', 'og', 'bb_core', 'bb_inbox', 'bb_addon',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installTransferFixture(['bb_addon']);
  }

  /**
   * A conductor of the source workspace.
   */
  private function conductor(int $groupId, string $name): BbConductorInterface {
    $project = $this->make('bb_project', ['name' => $name, 'group_id' => $groupId]);
    $conductor = $this->make('bb_conductor', ['label' => $name, 'project_id' => $project->id()]);
    self::assertInstanceOf(BbConductorInterface::class, $conductor);
    return $conductor;
  }

  /**
   * An identical target row takes the conductors; any other row moves.
   */
  public function testMergesIdenticalRowsAndMovesTheRest(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $group = $this->make('bb_group', ['name' => 'Clients', 'workspace_id' => $source->id()]);
    $targetGroup = $this->make('bb_group', ['name' => 'Internal', 'workspace_id' => $target->id()]);
    $moving = $this->conductor((int) $group->id(), 'Shop');
    $staying = $this->conductor((int) $targetGroup->id(), 'Intranet');
    $shared = $this->storeAddon(self::portsDefinition('1.0.0'), [$staying], (int) $target->id());
    $merged = $this->storeAddon(self::portsDefinition('1.0.0'), [$moving], (int) $source->id());
    $moved = $this->storeAddon(self::portsDefinition('2.0.0'), [$moving], (int) $source->id());

    $this->transfer()->transfer($source, $target, $this->owner);

    $this->assertNull($this->reloadOrNull('bb_addon', $merged->id()));
    $this->assertSame((int) $target->id(), $this->workspaceOf($moved));
    $conductors = array_map('intval', array_column($this->reload('bb_addon', $shared->id())->get('conductors')->getValue(), 'target_id'));
    sort($conductors);
    $this->assertSame([(int) $moving->id(), (int) $staying->id()], $conductors);
    // The conductor is listed on the merged row and the moved one.
    $ids = $this->container->get('entity_type.manager')->getStorage('bb_addon')->getQuery()->accessCheck(FALSE)
      ->condition('conductors', $moving->id())->execute();
    $ids = array_map('intval', array_values($ids));
    sort($ids);
    $this->assertSame([(int) $shared->id(), (int) $moved->id()], $ids);
    $this->assertNotEmpty($this->container->get(AddonRepository::class)->forConductor($moving));
  }

}
