<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel\Tool;

use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbTeamInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\og\Og;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A provisioner manages every team and team project of its bound workspace.
 */
#[Group('bb_api_key')]
#[RunTestsInSeparateProcesses]
final class ProvisionerWorkspaceReachTest extends ProvisionerToolTestBase {

  /**
   * The refusal for anything the caller may not manage.
   */
  private const string REFUSED = 'does not exist or you may not manage it';

  /**
   * A project of the lead's team, as krew looks it up by key.
   */
  private BbProjectInterface $teamProject;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setCurrentUser($this->lead);
    $this->teamProject = $this->project('PARKANDFLY', $this->foreignTeam);
    $this->setCurrentUser($this->provisioner);
  }

  /**
   * A team a person created takes the provisioner's bots without a hand-over.
   */
  public function testManagesPersonCreatedTeamOfItsWorkspace(): void {
    self::assertNull(Og::getMembership($this->foreignTeam, $this->provisioner));
    $bot = $this->userByUuid($this->outputs($this->runTool('bakers_service_account_create', [
      'team' => $this->foreignTeam->uuid(),
      'name' => 'parkandfly-bot',
      'workspace_role' => 'contributor',
      'team_role' => 'member',
    ]))['uuid']);
    self::assertNotNull(Og::getMembership($this->foreignTeam, $bot));

    $second = $this->secondPersonTeam();
    $this->outputs($this->runTool('bakers_team_member_add', [
      'team' => $second->uuid(),
      'account' => $bot->uuid(),
      'role' => 'reporter',
    ]));
    self::assertSame('reporter', $this->manager()->roleName($second, $bot));
  }

  /**
   * The provisioner finds a workspace project by key and updates it, no more.
   */
  public function testReadsAndUpdatesWorkspaceProjects(): void {
    self::assertSame([(int) $this->teamProject->id()], $this->projectIdsByKey('PARKANDFLY'));
    $project = $this->fresh($this->teamProject);
    self::assertTrue($project->access('view', $this->provisioner));
    self::assertTrue($project->access('update', $this->provisioner));
    self::assertFalse($project->access('delete', $this->provisioner));
    self::assertFalse($project->get('teams')->access('edit', $this->provisioner));
  }

  /**
   * Another workspace and another user's private project stay out of reach.
   */
  public function testReachStopsAtItsWorkspace(): void {
    $this->setCurrentUser($this->lead);
    $south = $this->container->get('entity_type.manager')->getStorage('bb_workspace')->create([
      'name' => 'Southside',
      'slug' => 'southside',
      'owner_user_id' => $this->lead->id(),
    ]);
    assert($south instanceof BbWorkspaceInterface);
    $south->save();
    $southTeam = $this->team('South crew', $this->lead, $south);
    $southProject = $this->project('SOUTH', $southTeam, $south);
    $private = $this->project('PRIVATE', NULL);
    $this->setCurrentUser($this->provisioner);

    $this->assertFailure($this->runTool('bakers_service_account_create', [
      'team' => $southTeam->uuid(),
      'name' => 'south-bot',
      'workspace_role' => 'contributor',
      'team_role' => 'member',
    ]), self::REFUSED);
    self::assertSame([], $this->createdBy($this->provisioner));
    self::assertSame([], $this->projectIdsByKey('SOUTH'));
    self::assertFalse($this->fresh($southProject)->access('update', $this->provisioner));
    self::assertSame([], $this->projectIdsByKey('PRIVATE'));
    self::assertFalse($this->fresh($private)->access('update', $this->provisioner));
  }

  /**
   * It adds neither itself nor a bot an administrator made to a team.
   */
  public function testCannotAddItselfOrBotsItDidNotCreate(): void {
    $adminMade = $this->serviceAccount('automation', $this->ownTeam);
    foreach ([$this->provisioner, $adminMade] as $account) {
      $this->assertFailure($this->runTool('bakers_team_member_add', [
        'team' => $this->foreignTeam->uuid(),
        'account' => $account->uuid(),
        'role' => 'member',
      ]), self::REFUSED);
      self::assertNull(Og::getMembership($this->foreignTeam, $account));
    }
  }

  /**
   * Without the flag neither a service account nor a person gains the reach.
   */
  public function testNoReachWithoutTheFlag(): void {
    $plain = $this->serviceAccount('plain', $this->ownTeam);
    foreach ([$plain, $this->actor] as $account) {
      $this->setCurrentUser($account);
      self::assertSame([], $this->projectIdsByKey('PARKANDFLY'), $account->getAccountName());
      self::assertFalse($this->fresh($this->teamProject)->access('update', $account), $account->getAccountName());
    }
  }

  /**
   * Creates a project in a new group of the workspace, for the given team.
   */
  private function project(string $key, ?BbTeamInterface $team, ?BbWorkspaceInterface $workspace = NULL): BbProjectInterface {
    $etm = $this->container->get('entity_type.manager');
    $group = $etm->getStorage('bb_group')->create([
      'name' => $key . ' group',
      'workspace_id' => ($workspace ?? $this->workspace)->id(),
    ]);
    $group->save();
    $project = $etm->getStorage('bb_project')->create([
      'name' => $key,
      'key' => $key,
      'group_id' => $group->id(),
      'owner_user_id' => $this->lead->id(),
      'teams' => $team === NULL ? [] : [$team->id()],
    ]);
    assert($project instanceof BbProjectInterface);
    $project->save();
    return $project;
  }

  /**
   * A second team the lead created in the provisioner's workspace.
   */
  private function secondPersonTeam(): BbTeamInterface {
    $this->setCurrentUser($this->lead);
    $team = $this->team('Second north crew', $this->lead);
    $this->setCurrentUser($this->provisioner);
    return $team;
  }

  /**
   * The project ids the current user finds by key.
   *
   * @return array<int>
   *   Project ids.
   */
  private function projectIdsByKey(string $key): array {
    $this->resetAccess();
    $ids = $this->container->get('entity_type.manager')->getStorage('bb_project')->getQuery()
      ->accessCheck(TRUE)
      ->condition('key', $key)
      ->execute();
    return array_map('intval', array_values($ids));
  }

  /**
   * The project as stored, with entity access answered afresh.
   */
  private function fresh(BbProjectInterface $project): BbProjectInterface {
    $this->resetAccess();
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_project')->loadUnchanged($project->id());
    assert($stored instanceof BbProjectInterface);
    return $stored;
  }

  /**
   * Drops memoised access and read scopes.
   */
  private function resetAccess(): void {
    $this->container->get('entity_type.manager')->getAccessControlHandler('bb_project')->resetCache();
    $this->container->get('bb_core.workspace_read_scope')->reset();
    $this->container->get('cache.static')->deleteAll();
  }

}
