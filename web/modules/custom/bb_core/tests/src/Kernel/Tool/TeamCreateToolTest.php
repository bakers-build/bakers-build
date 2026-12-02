<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\Core\Entity\ContentEntityInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Creates a team in one workspace under the scoped create check.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TeamCreateToolTest extends BakersToolTestBase {

  use ForeignWorkspaceTrait;
  use FullNameFieldTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og', 'link', 'text', 'filter', 'bb_core', 'tool',
    'serialization', 'consumers', 'simple_oauth', 'views', 'bb_api_key',
  ];

  /**
   * A contributor creates a team; the actor owns it and is its member.
   */
  public function testCreatesTeam(): void {
    $team = $this->createTeam('Delivery');
    self::assertSame($this->workspace->id(), $team->get('workspace_id')->target_id);
    self::assertSame($this->actor->id(), $team->get('owner_user_id')->target_id);
    self::assertTrue($this->container->get('og.membership_manager')->isMember($team, (int) $this->actor->id()));
  }

  /**
   * A service account holding the contributor rank creates a team too.
   */
  public function testServiceAccountCreatesTeam(): void {
    $this->installFullNameField();
    $service = $this->container->get('entity_type.manager')->getStorage('user')->create([
      'name' => 'service-ci-bbbbbbbb',
      'status' => 1,
      'bb_service_workspace' => $this->workspace->id(),
    ]);
    $service->save();
    $this->addMembership($this->workspace, $service, ['contributor']);
    $this->container->get('current_user')->setAccount($service);
    $team = $this->createTeam('Automation');
    self::assertSame($service->id(), $team->get('owner_user_id')->target_id);
    self::assertTrue($this->container->get('og.membership_manager')->isMember($team, (int) $service->id()));
    // It reads its own membership right away.
    $members = $this->outputs($this->runTool('bakers_team_members', ['team' => $team->uuid()]))['members'];
    self::assertSame(['service-ci-bbbbbbbb'], array_column($members, 'name'));
  }

  /**
   * Another workspace's contributor is refused, also as a guest here.
   */
  public function testRefusesWithoutScopedCreateAccess(): void {
    [, $stranger] = $this->foreignWorkspace();
    $values = ['workspace' => $this->workspace->uuid(), 'name' => 'Nope'];
    $this->assertFailure($this->runTool('bakers_team_create', $values), 'does not exist or is not readable');

    $this->addMembership($this->workspace, $stranger, ['guest']);
    $this->assertFailure($this->runTool('bakers_team_create', $values), 'You may not create teams');
    self::assertSame([], $this->teamStorage()->loadByProperties(['name' => 'Nope']));
  }

  /**
   * An invalid team is not saved.
   */
  public function testValidationFailureSavesNothing(): void {
    $name = str_repeat('x', 256);
    $result = $this->runTool('bakers_team_create', ['workspace' => $this->workspace->uuid(), 'name' => $name]);
    self::assertFalse($result->isSuccess());
    self::assertSame([], $this->teamStorage()->loadByProperties(['name' => $name]));
  }

  /**
   * The tool takes the workspace and name only.
   */
  public function testInputs(): void {
    $definition = $this->container->get('plugin.manager.tool')->getDefinition('bakers_team_create');
    self::assertSame(['workspace', 'name'], array_keys($definition->getInputDefinitions()));
  }

  /**
   * A new team never reaches a project its creator cannot already access.
   */
  public function testCreatorGainsNoForeignProjectAccess(): void {
    $etm = $this->container->get('entity_type.manager');
    $other_team = $etm->getStorage('bb_team')->create(['name' => 'other-team', 'workspace_id' => $this->workspace->id()]);
    $other_team->save();
    $group = $etm->getStorage('bb_group')->create(['name' => 'other-group', 'workspace_id' => $this->workspace->id()]);
    $group->save();
    $foreign = $etm->getStorage('bb_project')->create([
      'name' => 'foreign',
      'group_id' => $group->id(),
      'teams' => [$other_team->id()],
    ]);
    assert($foreign instanceof ContentEntityInterface);
    $foreign->save();
    // No site role: only team membership may make a project visible.
    $creator = $this->account('creator');
    $this->addMembership($this->workspace, $creator, ['contributor']);
    $this->container->get('current_user')->setAccount($creator);
    $accessible = $this->accessibleProjects();
    self::assertNotContains($foreign->id(), $accessible);

    $team = $this->createTeam('Reach');
    self::assertFalse($foreign->access('update', $creator));
    self::assertFalse($foreign->get('teams')->access('edit', $creator));

    // The team side is computed from the project side and never stored.
    $team->set('projects', [$foreign->id()]);
    $team->save();
    $stored = $etm->getStorage('bb_project')->loadUnchanged($foreign->id());
    assert($stored instanceof ContentEntityInterface);
    self::assertSame([$other_team->id()], array_column($stored->get('teams')->getValue(), 'target_id'));
    self::assertSame($accessible, $this->accessibleProjects());
  }

  /**
   * A contributor deletes the team they created, not another's.
   */
  public function testDeletesOwnTeamOnly(): void {
    $own = $this->createTeam('Own');
    self::assertTrue($own->access('delete', $this->actor));

    $other = $this->account('other', ['skill_user']);
    $this->addMembership($this->workspace, $other, ['contributor']);
    $this->container->get('current_user')->setAccount($other);
    $theirs = $this->createTeam('Theirs');
    $this->container->get('current_user')->setAccount($this->actor);
    self::assertFalse($theirs->access('delete', $this->actor));
  }

  /**
   * Creates a team through the tool as the current user and loads it.
   */
  private function createTeam(string $name): ContentEntityInterface {
    $values = ['workspace' => $this->workspace->uuid(), 'name' => $name];
    $out = $this->outputs($this->runTool('bakers_team_create', $values));
    self::assertSame($name, $out['name']);
    $stored = $this->teamStorage()->loadByProperties(['uuid' => $out['uuid']]);
    $stored = reset($stored);
    self::assertInstanceOf(ContentEntityInterface::class, $stored);
    return $stored;
  }

  /**
   * The team storage.
   */
  private function teamStorage(): mixed {
    return $this->container->get('entity_type.manager')->getStorage('bb_team');
  }

  /**
   * Ids of the projects the current user may view.
   *
   * @return array<int|string>
   *   Project ids, sorted.
   */
  private function accessibleProjects(): array {
    $ids = array_values($this->container->get('entity_type.manager')->getStorage('bb_project')->getQuery()->accessCheck(TRUE)->execute());
    sort($ids);
    return $ids;
  }

}
