<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel\Tool;

use Drupal\Core\Cache\Cache;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbTeamInterface;
use Drupal\og\Og;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A provisioner places projects in the teams it owns or adopted, no more.
 *
 * Adopted: a team of its bound workspace holding one of the bots it created.
 */
#[Group('bb_api_key')]
#[RunTestsInSeparateProcesses]
final class ProvisionerProjectPlacementTest extends ProvisionerToolTestBase {

  /**
   * A project lands in the lead's team once a bot of the provisioner is in it.
   */
  public function testCreatesProjectInAdoptedTeam(): void {
    self::assertSame(1, $this->teamViolations($this->newProject('EARLY', $this->foreignTeam)));
    $this->adopt($this->foreignTeam);
    self::assertSame(0, $this->teamViolations($this->newProject('ADOPTED', $this->foreignTeam)));
    self::assertSame(0, $this->teamViolations($this->newProject('OWN', $this->ownTeam)));
  }

  /**
   * Another workspace's team, or a team holding only others' bots, is refused.
   */
  public function testRefusesTeamsItDidNotAdopt(): void {
    self::assertGreaterThan(0, $this->teamViolations($this->newProject('SOUTH', $this->otherWorkspaceTeam())));

    $this->setCurrentUser($this->lead);
    $adminMade = $this->serviceAccount('automation', $this->foreignTeam);
    self::assertNotNull(Og::getMembership($this->foreignTeam, $adminMade));
    self::assertSame(1, $this->teamViolations($this->newProject('NORTH', $this->foreignTeam)));
  }

  /**
   * An adopted team joins an existing project, also one with several teams.
   */
  public function testAddsAdoptedTeamToExistingProject(): void {
    $this->setCurrentUser($this->lead);
    $second = $this->team('Second north crew', $this->lead);
    $third = $this->team('Third north crew', $this->lead);
    $single = $this->project('SINGLE', $second);
    $double = $this->project('DOUBLE', $second);
    $double->get('teams')->appendItem($third->id());
    $double->save();
    $this->adopt($this->foreignTeam);

    foreach (['single' => $single, 'double' => $double] as $label => $project) {
      $project = $this->stored($project);
      self::assertTrue($project->get('teams')->access('edit', $this->provisioner), $label);
      $project->get('teams')->appendItem($this->foreignTeam->id());
      self::assertSame(0, $this->teamViolations($project), $label);
    }
  }

  /**
   * It only adds teams it adopted: removing, replacing or foreign teams fail.
   */
  public function testCannotRemoveReplaceOrAddForeignTeams(): void {
    $this->setCurrentUser($this->lead);
    $second = $this->team('Second north crew', $this->lead);
    $unadopted = $this->team('Unadopted crew', $this->lead);
    $project = $this->project('KEEP', $second);
    $this->adopt($this->foreignTeam);

    $removed = $this->stored($project);
    $removed->set('teams', []);
    self::assertGreaterThan(0, $this->teamViolations($removed), 'removed');

    $replaced = $this->stored($project);
    $replaced->set('teams', [$this->foreignTeam->id()]);
    self::assertGreaterThan(0, $this->teamViolations($replaced), 'replaced');

    foreach (['unadopted' => $unadopted, 'foreign' => $this->otherWorkspaceTeam()] as $label => $team) {
      $added = $this->stored($project);
      $added->get('teams')->appendItem($team->id());
      self::assertGreaterThan(0, $this->teamViolations($added), $label);
    }
  }

  /**
   * The lead keeps every right; the provisioner deletes nothing it adopted.
   */
  public function testPersonRightsAndDeleteUnchanged(): void {
    $this->setCurrentUser($this->lead);
    $project = $this->project('LEADS', $this->foreignTeam);
    $this->adopt($this->foreignTeam);

    $project = $this->stored($project);
    foreach (['view', 'update', 'delete'] as $operation) {
      self::assertTrue($project->access($operation, $this->lead), $operation);
    }
    self::assertTrue($project->get('teams')->access('edit', $this->lead));
    $this->setCurrentUser($this->lead);
    $project->set('teams', []);
    self::assertCount(0, $project->get('teams')->validate());

    $project = $this->stored($project);
    self::assertFalse($project->access('delete', $this->provisioner));
    self::assertFalse($this->foreignTeam->access('delete', $this->provisioner));
  }

  /**
   * Creates a bot of the provisioner in the team.
   */
  private function adopt(BbTeamInterface $team): UserInterface {
    $this->setCurrentUser($this->provisioner);
    $bot = $this->userByUuid($this->outputs($this->runTool('bakers_service_account_create', [
      'team' => $team->uuid(),
      'name' => 'bot-' . $team->id(),
      'workspace_role' => 'contributor',
      'team_role' => 'member',
    ]))['uuid']);
    Cache::invalidateTags(['og_membership_list']);
    return $bot;
  }

  /**
   * An unsaved project the provisioner places in the given teams.
   */
  private function newProject(string $key, BbTeamInterface ...$teams): BbProjectInterface {
    $this->setCurrentUser($this->provisioner);
    $etm = $this->container->get('entity_type.manager');
    $group = $etm->getStorage('bb_group')->create([
      'name' => $key . ' group',
      'workspace_id' => $this->workspace->id(),
    ]);
    $group->save();
    $project = $etm->getStorage('bb_project')->create([
      'name' => $key,
      'key' => $key,
      'group_id' => $group->id(),
      'owner_user_id' => $this->provisioner->id(),
      'teams' => array_map(fn (BbTeamInterface $team) => $team->id(), $teams),
    ]);
    assert($project instanceof BbProjectInterface);
    return $project;
  }

  /**
   * The project as stored, with access answered afresh.
   */
  private function stored(BbProjectInterface $project): BbProjectInterface {
    $etm = $this->container->get('entity_type.manager');
    $etm->getAccessControlHandler('bb_project')->resetCache();
    $this->container->get('bb_core.workspace_read_scope')->reset();
    Cache::invalidateTags(['og_membership_list']);
    $stored = $etm->getStorage('bb_project')->loadUnchanged($project->id());
    assert($stored instanceof BbProjectInterface);
    return $stored;
  }

  /**
   * The number of violations on the project's teams.
   */
  private function teamViolations(BbProjectInterface $project): int {
    Cache::invalidateTags(['og_membership_list']);
    $this->setCurrentUser($this->provisioner);
    return count($project->get('teams')->validate());
  }

}
