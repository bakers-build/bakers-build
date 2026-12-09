<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel\Tool;

use Drupal\bb_core\Entity\BbTeamInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\og\Og;
use Drupal\tool\FormattedToolResultInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A provisioner adds its own bots to teams of its workspace, nothing else.
 */
#[Group('bb_api_key')]
#[RunTestsInSeparateProcesses]
final class TeamMemberAddToolTest extends ProvisionerToolTestBase {

  /**
   * The refusal for anything the caller may not manage.
   */
  private const string REFUSED = 'does not exist or you may not manage it';

  /**
   * A bot the provisioner created.
   */
  private UserInterface $bot;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->bot = $this->userByUuid($this->outputs($this->runTool('bakers_service_account_create', [
      'team' => $this->ownTeam->uuid(),
      'name' => 'member-bot',
      'workspace_role' => 'contributor',
      'team_role' => 'member',
    ]))['uuid']);
  }

  /**
   * The own bot joins a second own team as reporter, then member; repeatable.
   */
  public function testAddsOwnBotToOwnTeam(): void {
    $second = $this->team('Second crew', $this->provisioner);
    $input = ['team' => $second->uuid(), 'account' => $this->bot->uuid(), 'role' => 'reporter'];
    $this->outputs($this->runTool('bakers_team_member_add', $input));
    $this->outputs($this->runTool('bakers_team_member_add', $input));
    self::assertSame('reporter', $this->manager()->roleName($second, $this->bot));

    $this->outputs($this->runTool('bakers_team_member_add', ['role' => 'member'] + $input));
    $this->container->get('entity_type.manager')->getStorage('og_membership')->resetCache();
    self::assertNotNull(Og::getMembership($second, $this->bot));
    self::assertNull($this->manager()->roleName($second, $this->bot));
  }

  /**
   * Lead and owner ranks, foreign workspaces and accounts are refused.
   */
  public function testRefusals(): void {
    $second = $this->team('Second crew', $this->provisioner);
    $this->assertFailure($this->add($second, $this->bot, 'lead'), 'is not a team role');
    $this->assertFailure($this->add($second, $this->bot, 'owner'), 'is not a team role');
    $southTeam = $this->otherWorkspaceTeam();
    $this->assertFailure($this->add($southTeam, $this->bot, 'member'), self::REFUSED);

    $adminMade = $this->serviceAccount('automation', $this->ownTeam);
    foreach ([$adminMade, $this->actor, $this->lead] as $account) {
      $this->assertFailure($this->add($second, $account, 'member'), self::REFUSED);
      self::assertNull(Og::getMembership($second, $account));
    }
    self::assertNull(Og::getMembership($southTeam, $this->bot));
  }

  /**
   * A team of another workspace is refused.
   */
  public function testRefusesTeamOfAnotherWorkspace(): void {
    $this->setCurrentUser($this->lead);
    $south = $this->container->get('entity_type.manager')->getStorage('bb_workspace')->create([
      'name' => 'Southside',
      'slug' => 'southside',
    ]);
    assert($south instanceof BbWorkspaceInterface);
    $south->save();
    $southTeam = $this->team('South crew', $this->lead, $south);
    $this->setCurrentUser($this->provisioner);
    $this->assertFailure($this->add($southTeam, $this->bot, 'member'), self::REFUSED);
    self::assertNull(Og::getMembership($southTeam, $this->bot));
  }

  /**
   * A human contributor adds nobody to a team it owns.
   */
  public function testRefusesHumanContributor(): void {
    $this->setCurrentUser($this->actor);
    $humanTeam = $this->team('Human crew', $this->actor);
    $this->assertFailure($this->add($humanTeam, $this->bot, 'member'), self::REFUSED);
    self::assertNull(Og::getMembership($humanTeam, $this->bot));
  }

  /**
   * A service account without the flag adds nobody, not even to its team.
   */
  public function testRefusesUnflaggedServiceAccount(): void {
    $plain = $this->serviceAccount('plain', $this->foreignTeam);
    $this->setCurrentUser($plain);
    $plainTeam = $this->team('Plain crew', $plain);
    $this->assertFailure($this->add($plainTeam, $this->bot, 'member'), self::REFUSED);
    self::assertNull(Og::getMembership($plainTeam, $this->bot));
  }

  /**
   * Runs the tool for one team, account and role.
   */
  private function add(BbTeamInterface $team, UserInterface $account, string $role): FormattedToolResultInterface {
    $input = ['team' => $team->uuid(), 'account' => $account->uuid(), 'role' => $role];
    return $this->runTool('bakers_team_member_add', $input);
  }

}
