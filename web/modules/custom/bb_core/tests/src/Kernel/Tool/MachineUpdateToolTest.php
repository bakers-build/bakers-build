<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Disables and enables a machine by UUID.
 *
 * Who besides the owner may is covered by MachineTeamVisibilityTest.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class MachineUpdateToolTest extends BakersToolTestBase {

  use ForeignWorkspaceTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_machine');
  }

  /**
   * The owner disables and enables its machine.
   */
  public function testOwnerDisablesAndEnables(): void {
    $machine = $this->machine((int) $this->actor->id());
    foreach ([FALSE, TRUE] as $active) {
      self::assertSame(
        ['uuid' => $machine->uuid(), 'active' => $active],
        $this->outputs($this->runTool('bakers_machine_update', ['machine' => $machine->uuid(), 'active' => $active])),
      );
      self::assertSame($active, $this->stored($machine));
    }
    self::assertFalse($this->runTool('bakers_machine_update', ['machine' => $machine->uuid()])->isSuccess());
  }

  /**
   * A machine the caller cannot view reads as unknown.
   */
  public function testHidesForeignMachines(): void {
    $machine = $this->machine((int) $this->account('stranger')->id());
    $this->assertFailure(
      $this->runTool('bakers_machine_update', ['machine' => $machine->uuid(), 'active' => FALSE]),
      'does not exist or is not readable',
    );
    self::assertTrue($this->stored($machine));
  }

  /**
   * Who views a machine but does not own it learns who may.
   */
  public function testNamesWhoMay(): void {
    Role::load('skill_user')->grantPermission('view bb_machine')->save();
    $machine = $this->machine((int) $this->account('stranger')->id());
    $this->assertFailure(
      $this->runTool('bakers_machine_update', ['machine' => $machine->uuid(), 'active' => FALSE]),
      'only the owner, or an admin of the workspace of the service account that owns it',
    );
    self::assertTrue($this->stored($machine));
  }

  /**
   * A machine of the account.
   */
  private function machine(int $owner): ContentEntityInterface {
    return $this->entity('bb_machine', ['name' => 'box', 'host_key' => 'box', 'owner_user_id' => $owner]);
  }

  /**
   * Whether the stored machine is enabled.
   */
  private function stored(ContentEntityInterface $machine): bool {
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_machine')->loadUnchanged($machine->id());
    self::assertInstanceOf(ContentEntityInterface::class, $stored);
    return (bool) $stored->get('active')->value;
  }

}
