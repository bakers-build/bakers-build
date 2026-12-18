<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Sets the owner-only autostart flag of a conductor.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ConductorUpdateToolTest extends BakersToolTestBase {

  use ForeignWorkspaceTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_machine');
    // What a conductor's owner holds to manage its own registration.
    Role::load('skill_user')->grantPermissions(['view bb_conductor', 'register bakers conductor'])->save();
  }

  /**
   * The owner sets and clears the flag, and the list shows it.
   */
  public function testOwnerSetsAndClearsAutostart(): void {
    $conductor = $this->conductor();
    foreach ([TRUE, FALSE] as $flag) {
      self::assertSame(
        ['uuid' => $conductor->uuid(), 'autostart' => $flag],
        $this->outputs($this->runTool('bakers_conductor_update', $this->input($conductor, $flag))),
      );
      $rows = $this->outputs($this->runTool('bakers_conductor_list', ['project' => 'TOOLPROJEC']))['conductors'];
      self::assertSame($flag, $rows[0]['autostart']);
    }
  }

  /**
   * A team member who does not own the conductor is refused.
   */
  public function testRefusesAnotherMember(): void {
    $conductor = $this->conductor();
    $member = $this->account('north-guest', ['skill_user']);
    $this->addMembership($this->workspace, $member, ['contributor']);
    $this->addMembership($this->project->get('teams')->entity, $member);
    $this->container->get('current_user')->setAccount($member);
    $this->assertFailure($this->runTool('bakers_conductor_update', $this->input($conductor, TRUE)), 'may not change');
    $reloaded = $this->container->get('entity_type.manager')->getStorage('bb_conductor')->loadUnchanged($conductor->id());
    assert($reloaded instanceof ContentEntityInterface);
    self::assertFalse((bool) $reloaded->get('autostart')->value);
  }

  /**
   * Values that are no boolean spelling fail the schema.
   *
   * The framework coerces yes and 1.
   */
  public function testRejectsNonBoolean(): void {
    $conductor = $this->conductor();
    foreach (['maybe', 2] as $value) {
      self::assertFalse($this->runTool('bakers_conductor_update', $this->input($conductor, $value))->isSuccess());
    }
  }

  /**
   * An unknown UUID is refused.
   */
  public function testRefusesUnknownConductor(): void {
    $uuid = '11111111-1111-4111-8111-111111111111';
    $this->assertFailure($this->runTool('bakers_conductor_update', ['conductor' => $uuid, 'autostart' => TRUE]), 'does not exist or is not readable');
  }

  /**
   * The tool input for one conductor.
   *
   * @return array<string, mixed>
   *   The input values.
   */
  private function input(ContentEntityInterface $conductor, mixed $flag): array {
    return ['conductor' => $conductor->uuid(), 'autostart' => $flag];
  }

  /**
   * A conductor of the project owned by the actor.
   */
  private function conductor(): ContentEntityInterface {
    return $this->entity('bb_conductor', [
      'conductor_id' => $this->randomMachineName(),
      'label' => 'mine',
      'owner_user_id' => $this->actor->id(),
      'status' => 'online',
      'project_id' => $this->project->id(),
    ]);
  }

}
