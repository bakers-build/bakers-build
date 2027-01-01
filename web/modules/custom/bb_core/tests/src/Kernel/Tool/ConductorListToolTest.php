<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\Core\Entity\ContentEntityInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Lists one readable project's conductors.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ConductorListToolTest extends BakersToolTestBase {

  use ForeignWorkspaceTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Owner names must be display names, not account names.
    $this->enableModules(['bb_display_name_test']);
    $this->installEntitySchema('bb_machine');
  }

  /**
   * Only the project's conductors, by label, disabled ones on request.
   */
  public function testListsTheProjectsConductors(): void {
    $online = $this->conductor('b-online', (int) $this->project->id(), 'online');
    $offline = $this->conductor('a-offline', (int) $this->project->id(), 'offline', FALSE);
    $other = $this->entity('bb_project', [
      'name' => 'other-project',
      'group_id' => $this->project->get('group_id')->target_id,
      'teams' => $this->project->get('teams')->getValue(),
    ]);
    $this->conductor('c-elsewhere', (int) $other->id(), 'online');
    $row = fn (ContentEntityInterface $conductor, bool $active, string $status): array => [
      'uuid' => $conductor->uuid(),
      'conductor_id' => $conductor->get('conductor_id')->value,
      'label' => $conductor->label(),
      'active' => $active,
      'status' => $status,
      'machine' => NULL,
      'owner' => ['uuid' => $this->actor->uuid(), 'name' => 'Display ' . $this->actor->getAccountName()],
      'assignment_setting' => 'machine',
      'assignment' => 'forbid',
      'autostart' => FALSE,
      'executor' => NULL,
    ];
    self::assertSame([
      'conductors' => [$row($online, TRUE, 'online')],
      'next_offset' => NULL,
    ], $this->outputs($this->runTool('bakers_conductor_list', ['project' => 'TOOLPROJEC'])));
    self::assertSame([
      'conductors' => [$row($offline, FALSE, 'offline'), $row($online, TRUE, 'online')],
      'next_offset' => NULL,
    ], $this->outputs($this->runTool('bakers_conductor_list', ['project' => 'TOOLPROJEC', 'include_disabled' => TRUE])));

    $first = $this->outputs($this->runTool('bakers_conductor_list', [
      'project' => $this->project->uuid(),
      'include_disabled' => TRUE,
      'limit' => 1,
    ]));
    self::assertSame([$row($offline, FALSE, 'offline')], $first['conductors']);
    self::assertSame(1, $first['next_offset']);
  }

  /**
   * Runners of a disabled machine are disabled, and no page counts them.
   */
  public function testPagesOverRunnersOfDisabledMachine(): void {
    $machine = $this->entity('bb_machine', [
      'name' => 'box-off',
      'host_key' => 'box-off',
      'owner_user_id' => $this->actor->id(),
      'active' => FALSE,
    ]);
    $project = (int) $this->project->id();
    $this->conductor('a', $project, 'online');
    $this->conductor('b-off', $project, 'online', TRUE, (int) $machine->id());
    $this->conductor('c', $project, 'online');

    $page = fn (array $values): array => $this->outputs($this->runTool('bakers_conductor_list', $values + [
      'project' => 'TOOLPROJEC',
      'limit' => 1,
    ]));
    $first = $page([]);
    self::assertSame(['a'], array_column($first['conductors'], 'label'));
    self::assertSame(1, $first['next_offset']);
    $second = $page(['offset' => 1]);
    self::assertSame(['c'], array_column($second['conductors'], 'label'));
    self::assertNull($second['next_offset']);
    $all = $page(['include_disabled' => TRUE, 'limit' => 50]);
    self::assertSame(['a' => TRUE, 'b-off' => FALSE, 'c' => TRUE], array_column($all['conductors'], 'active', 'label'));
  }

  /**
   * The machine_id is returned even when another account owns the machine.
   */
  public function testReturnsMachineId(): void {
    $machine = $this->entity('bb_machine', [
      'name' => 'box-a',
      'host_key' => 'box-a',
      'owner_user_id' => $this->account('machine-owner')->id(),
    ]);
    $this->conductor('on-box', (int) $this->project->id(), 'online', TRUE, (int) $machine->id());
    $rows = $this->outputs($this->runTool('bakers_conductor_list', ['project' => 'TOOLPROJEC']))['conductors'];
    self::assertSame('box-a', $rows[0]['machine']);
  }

  /**
   * The effective assignment follows the machine unless the conductor sets it.
   */
  public function testShowsAssignment(): void {
    $machine = $this->entity('bb_machine', [
      'name' => 'box-f',
      'host_key' => 'box-f',
      'owner_user_id' => $this->actor->id(),
      'assignment' => 'forbid',
    ]);
    $this->conductor('follows', (int) $this->project->id(), 'online', TRUE, (int) $machine->id());
    $rows = $this->outputs($this->runTool('bakers_conductor_list', ['project' => 'TOOLPROJEC']))['conductors'];
    self::assertSame(['machine', 'forbid'], [$rows[0]['assignment_setting'], $rows[0]['assignment']]);
  }

  /**
   * The autostart flag is listed, off by default.
   */
  public function testReturnsAutostart(): void {
    $on = $this->conductor('a-on', (int) $this->project->id(), 'online');
    $on->set('autostart', TRUE)->save();
    $this->conductor('b-off', (int) $this->project->id(), 'online');
    $rows = $this->outputs($this->runTool('bakers_conductor_list', ['project' => 'TOOLPROJEC']))['conductors'];
    self::assertSame([TRUE, FALSE], array_column($rows, 'autostart'));
  }

  /**
   * The executor a runner reported is listed, null when it is unknown.
   */
  public function testReturnsExecutor(): void {
    $this->conductor('a-reports', (int) $this->project->id(), 'online')->set('executor', 'herdr-core')->save();
    $this->conductor('b-older', (int) $this->project->id(), 'online');
    $rows = $this->outputs($this->runTool('bakers_conductor_list', ['project' => 'TOOLPROJEC']))['conductors'];
    self::assertSame(['herdr-core', NULL], array_column($rows, 'executor'));
  }

  /**
   * A foreign contributor cannot name the project.
   */
  public function testRefusesForeignProject(): void {
    $this->conductor('secret', (int) $this->project->id(), 'online');
    [, $stranger] = $this->foreignWorkspace();
    $this->container->get('current_user')->setAccount($stranger);
    $this->assertFailure($this->runTool('bakers_conductor_list', ['project' => 'TOOLPROJEC']), 'does not exist or is not readable');
  }

  /**
   * The inputs are an explicit allowlist.
   */
  public function testInputAllowlist(): void {
    $definition = $this->container->get('plugin.manager.tool')->getDefinition('bakers_conductor_list');
    self::assertSame(['project', 'include_disabled', 'limit', 'offset'], array_keys($definition->getInputDefinitions()));
  }

  /**
   * A conductor of the given project owned by the actor.
   */
  private function conductor(string $label, int $project_id, string $status, bool $active = TRUE, ?int $machine_id = NULL): ContentEntityInterface {
    return $this->entity('bb_conductor', [
      'conductor_id' => $this->randomMachineName(),
      'label' => $label,
      'owner_user_id' => $this->actor->id(),
      'active' => $active,
      'status' => $status,
      'project_id' => $project_id,
      'machine' => $machine_id,
    ]);
  }

}
