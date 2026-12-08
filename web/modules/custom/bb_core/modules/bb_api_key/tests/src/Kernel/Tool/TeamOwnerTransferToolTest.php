<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel\Tool;

use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbTeamInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Members\OwnershipTransfer;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\og\Og;
use Drupal\tool\FormattedToolResultInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A workspace administrator hands a person's team to a provisioner.
 */
#[Group('bb_api_key')]
#[RunTestsInSeparateProcesses]
final class TeamOwnerTransferToolTest extends ProvisionerToolTestBase {

  /**
   * The one refusal of the transfer tool.
   */
  private const string REFUSED = 'does not exist or you may not transfer its ownership to that account';

  /**
   * The refusal of the service-account tools.
   */
  private const string MAY_NOT_MANAGE = 'does not exist or you may not manage it';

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
    $etm = $this->container->get('entity_type.manager');
    $group = $etm->getStorage('bb_group')->create(['name' => 'Parking', 'workspace_id' => $this->workspace->id()]);
    $group->save();
    $project = $etm->getStorage('bb_project')->create([
      'name' => 'Park and fly',
      'key' => 'PARKANDFLY',
      'group_id' => $group->id(),
      'teams' => [$this->foreignTeam->id()],
    ]);
    assert($project instanceof BbProjectInterface);
    $project->save();
    $this->teamProject = $project;
    $this->setCurrentUser($this->provisioner);
  }

  /**
   * After the hand-over the provisioner runs the team and its projects.
   */
  public function testAdministratorHandsTeamToProvisioner(): void {
    $outputs = $this->outputs($this->handOver($this->foreignTeam));
    self::assertSame($this->provisioner->uuid(), $outputs['owner']);
    self::assertSame($this->lead->uuid(), $outputs['previous_owner']);
    self::assertSame((int) $this->provisioner->id(), (int) $this->reloadTeam($this->foreignTeam)->get('owner_user_id')->target_id);

    $this->setCurrentUser($this->provisioner);
    $bot = $this->userByUuid($this->outputs($this->runTool('bakers_service_account_create', [
      'team' => $this->foreignTeam->uuid(),
      'name' => 'parkandfly-bot',
      'workspace_role' => 'contributor',
      'team_role' => 'member',
    ]))['uuid']);
    $this->outputs($this->runTool('bakers_team_member_add', [
      'team' => $this->foreignTeam->uuid(),
      'account' => $bot->uuid(),
      'role' => 'reporter',
    ]));
    self::assertSame('reporter', $this->manager()->roleName($this->foreignTeam, $bot));

    // Still only the bots it created.
    $adminMade = $this->serviceAccount('automation', $this->ownTeam);
    $this->setCurrentUser($this->provisioner);
    $this->assertFailure($this->runTool('bakers_team_member_add', [
      'team' => $this->foreignTeam->uuid(),
      'account' => $adminMade->uuid(),
      'role' => 'member',
    ]), 'does not exist or you may not manage it');

    $ids = $this->container->get('entity_type.manager')->getStorage('bb_project')->getQuery()
      ->accessCheck(TRUE)
      ->condition('key', 'PARKANDFLY')
      ->execute();
    self::assertSame([(int) $this->teamProject->id()], array_map('intval', array_values($ids)));
    $project = $this->freshProject();
    self::assertTrue($project->access('update', $this->provisioner));
    self::assertFalse($project->access('delete', $this->provisioner));
    self::assertFalse($project->get('teams')->access('edit', $this->provisioner));
  }

  /**
   * A provisioner cannot hand a team to itself, through the tool or an update.
   */
  public function testProvisionerCannotTakeTeamItself(): void {
    $this->setCurrentUser($this->lead);
    $this->addMembership($this->foreignTeam, $this->provisioner);
    $this->setCurrentUser($this->provisioner);
    $this->assertFailure($this->transfer($this->foreignTeam, $this->provisioner->uuid()), self::REFUSED);
    self::assertSame((int) $this->lead->id(), (int) $this->reloadTeam($this->foreignTeam)->get('owner_user_id')->target_id);

    self::assertFalse($this->foreignTeam->access('update', $this->provisioner));
    self::assertFalse($this->freshProject()->access('update', $this->provisioner));
  }

  /**
   * Unknown team, refused caller and non-member target read the same.
   */
  public function testRefusalIsOneMessage(): void {
    $this->setCurrentUser($this->lead);
    $this->assertFailure($this->transfer(NULL, $this->provisioner->uuid()), self::REFUSED);
    // Not a member of the team yet: nothing is written.
    $this->assertFailure($this->transfer($this->foreignTeam, $this->provisioner->uuid()), self::REFUSED);
    $this->assertFailure($this->transfer($this->foreignTeam, 'nobody'), self::REFUSED);
    self::assertSame((int) $this->lead->id(), (int) $this->reloadTeam($this->foreignTeam)->get('owner_user_id')->target_id);
    self::assertNull(Og::getMembership($this->foreignTeam, $this->provisioner));

    // A Contributor, even a team lead, does not transfer a foreign team.
    $this->addMembership($this->foreignTeam, $this->actor, ['lead']);
    $this->setCurrentUser($this->actor);
    $this->assertFailure($this->transfer($this->foreignTeam, $this->actor->getAccountName()), self::REFUSED);
    self::assertSame((int) $this->lead->id(), (int) $this->reloadTeam($this->foreignTeam)->get('owner_user_id')->target_id);

    // The service-account tools keep their own message for a team not handed.
    $this->setCurrentUser($this->provisioner);
    $this->assertFailure($this->runTool('bakers_service_account_create', [
      'team' => $this->foreignTeam->uuid(),
      'name' => 'too-early',
      'workspace_role' => 'contributor',
      'team_role' => 'member',
    ]), self::MAY_NOT_MANAGE);
  }

  /**
   * Transferring the team back to a person ends the hand-over.
   */
  public function testHandBackRevokes(): void {
    $this->outputs($this->handOver($this->foreignTeam));
    $this->outputs($this->transfer($this->foreignTeam, $this->lead->getAccountName()));
    self::assertSame((int) $this->lead->id(), (int) $this->reloadTeam($this->foreignTeam)->get('owner_user_id')->target_id);

    $this->setCurrentUser($this->provisioner);
    $this->assertFailure($this->runTool('bakers_service_account_create', [
      'team' => $this->foreignTeam->uuid(),
      'name' => 'after-hand-back',
      'workspace_role' => 'contributor',
      'team_role' => 'member',
    ]), self::MAY_NOT_MANAGE);
    self::assertFalse($this->freshProject()->access('update', $this->provisioner));
  }

  /**
   * The owner and the team's workspace administrators may transfer; teams only.
   */
  public function testWhoMayTransfer(): void {
    $rule = $this->container->get('bb_core.ownership_transfer');
    assert($rule instanceof OwnershipTransfer);
    self::assertTrue($rule->mayTransfer($this->foreignTeam, $this->lead));
    self::assertTrue($rule->mayTransfer($this->ownTeam, $this->lead), 'admin of the workspace');
    self::assertTrue($rule->mayTransfer($this->ownTeam, $this->provisioner), 'owner');
    self::assertFalse($rule->mayTransfer($this->foreignTeam, $this->provisioner));
    self::assertFalse($rule->mayTransfer($this->foreignTeam, $this->actor), 'contributor');
    self::assertFalse($rule->mayTransfer(NULL, $this->lead));

    // Workspaces and groups keep the owner-only rule.
    self::assertFalse($rule->mayTransfer($this->workspace, $this->lead));
    $group = $this->teamProject->get('group_id')->entity;
    self::assertInstanceOf(ContentEntityInterface::class, $group);
    self::assertFalse($rule->mayTransfer($group, $this->actor));

    // An administrator of another workspace does not reach this one's teams.
    $this->setCurrentUser($this->lead);
    $south = $this->container->get('entity_type.manager')->getStorage('bb_workspace')
      ->create(['name' => 'Southside', 'slug' => 'southside']);
    assert($south instanceof BbWorkspaceInterface);
    $south->save();
    $southLead = $this->account('south-lead');
    $this->addMembership($south, $southLead, ['lead']);
    self::assertFalse($rule->mayTransfer($this->foreignTeam, $southLead));
  }

  /**
   * The lead adds the provisioner as member and transfers the team to it.
   */
  private function handOver(BbTeamInterface $team): FormattedToolResultInterface {
    $this->setCurrentUser($this->lead);
    $this->outputs($this->runTool('bakers_team_member_add', [
      'team' => $team->uuid(),
      'account' => $this->provisioner->uuid(),
      'role' => 'member',
    ]));
    return $this->transfer($team, $this->provisioner->uuid());
  }

  /**
   * Runs the transfer tool as the current user.
   */
  private function transfer(?BbTeamInterface $team, string $user): FormattedToolResultInterface {
    return $this->runTool('bakers_team_owner_transfer', [
      'team' => $team?->uuid() ?? '00000000-0000-4000-8000-000000000000',
      'user' => $user,
    ]);
  }

  /**
   * The team as stored.
   */
  private function reloadTeam(BbTeamInterface $team): BbTeamInterface {
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_team')->loadUnchanged($team->id());
    assert($stored instanceof BbTeamInterface);
    return $stored;
  }

  /**
   * The project as stored, with entity access answered afresh.
   */
  private function freshProject(): BbProjectInterface {
    $etm = $this->container->get('entity_type.manager');
    $etm->getAccessControlHandler('bb_project')->resetCache();
    $this->container->get('cache.static')->deleteAll();
    $project = $etm->getStorage('bb_project')->loadUnchanged($this->teamProject->id());
    assert($project instanceof BbProjectInterface);
    return $project;
  }

}
