<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel\Tool;

use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\consumers\Entity\ConsumerInterface;
use Drupal\og\Og;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A provisioner service account creates bots in teams it owns, nowhere else.
 */
#[Group('bb_api_key')]
#[RunTestsInSeparateProcesses]
final class ServiceAccountCreateToolTest extends ProvisionerToolTestBase {

  /**
   * The bot lands in the own team at the chosen ranks with its first key.
   */
  public function testCreatesOwnBot(): void {
    $out = $this->outputs($this->runTool('bakers_service_account_create', $this->input()));

    $bot = $this->userByUuid($out['uuid']);
    self::assertSame($out['name'], $bot->getAccountName());
    self::assertStringStartsWith('service-deploy-bot-', $bot->getAccountName());
    self::assertSame((int) $this->workspace->id(), $this->manager()->workspaceId($bot));
    self::assertSame((int) $this->provisioner->id(), $this->provisioner()->creatorId($bot));
    self::assertFalse($this->provisioner()->isProvisioner($bot));
    $workspace = $this->workspace;
    assert($workspace instanceof BbWorkspaceInterface);
    self::assertSame('contributor', $this->manager()->roleName($workspace, $bot));
    self::assertNotNull(Og::getMembership($this->ownTeam, $bot));
    self::assertNull($this->manager()->roleName($this->ownTeam, $bot));

    $consumers = $this->manager()->managedConsumers($bot);
    self::assertCount(1, $consumers);
    $consumer = reset($consumers);
    self::assertInstanceOf(ConsumerInterface::class, $consumer);
    self::assertSame($out['client_id'], $consumer->get('client_id')->value);
    self::assertSame('Deploy', $consumer->label());
    self::assertNotSame('', $out['secret']);
  }

  /**
   * Admin, lead and owner ranks are refused and nothing is created.
   */
  public function testRefusesRanksAboveContributorAndReporter(): void {
    $this->assertFailure($this->runTool('bakers_service_account_create', $this->input(['workspace_role' => 'lead'])), 'is not a workspace role');
    $this->assertFailure($this->runTool('bakers_service_account_create', $this->input(['team_role' => 'lead'])), 'is not a team role');
    $this->assertFailure($this->runTool('bakers_service_account_create', $this->input(['team_role' => 'owner'])), 'is not a team role');
    self::assertSame([], $this->createdBy($this->provisioner));
  }

  /**
   * A team of the same workspace the provisioner does not own is refused.
   */
  public function testRefusesTeamNotOwned(): void {
    $result = $this->runTool('bakers_service_account_create', $this->input(['team' => $this->foreignTeam->uuid()]));
    $this->assertFailure($result, 'does not exist or you may not manage it');
    self::assertSame([], $this->createdBy($this->provisioner));
  }

  /**
   * A team in another workspace is refused.
   */
  public function testRefusesTeamOfAnotherWorkspace(): void {
    $south = $this->container->get('entity_type.manager')->getStorage('bb_workspace')->create([
      'name' => 'Southside',
      'slug' => 'southside',
      'owner_user_id' => $this->lead->id(),
    ]);
    assert($south instanceof BbWorkspaceInterface);
    $south->save();
    $southTeam = $this->team('South crew', $this->lead, $south);

    $result = $this->runTool('bakers_service_account_create', $this->input(['team' => $southTeam->uuid()]));
    $this->assertFailure($result, 'does not exist or you may not manage it');
    self::assertSame([], $this->createdBy($this->provisioner));
  }

  /**
   * A service account without the flag, and a bot, create nothing.
   */
  public function testRefusesUnflaggedServiceAccountAndBot(): void {
    $plain = $this->serviceAccount('plain', $this->foreignTeam);
    $this->setCurrentUser($plain);
    $plainTeam = $this->team('Plain crew', $plain);
    $this->assertFailure($this->runTool('bakers_service_account_create', $this->input(['team' => $plainTeam->uuid()])), 'does not exist or you may not manage it');
    self::assertSame([], $this->createdBy($plain));

    $this->setCurrentUser($this->provisioner);
    $bot = $this->userByUuid($this->outputs($this->runTool('bakers_service_account_create', $this->input()))['uuid']);
    $this->setCurrentUser($bot);
    $botTeam = $this->team('Bot crew', $bot);
    $this->assertFailure($this->runTool('bakers_service_account_create', $this->input(['team' => $botTeam->uuid()])), 'does not exist or you may not manage it');
    self::assertSame([], $this->createdBy($bot));
  }

  /**
   * A human contributor gains nothing from owning a team.
   */
  public function testRefusesHumanContributor(): void {
    $this->setCurrentUser($this->actor);
    $team = $this->team('Human crew', $this->actor);
    $this->assertFailure($this->runTool('bakers_service_account_create', $this->input(['team' => $team->uuid()])), 'does not exist or you may not manage it');
    self::assertSame([], $this->createdBy($this->actor));
  }

  /**
   * Tool input for a bot in the own team, with overrides.
   *
   * @param array<string, string> $overrides
   *   Values replacing the defaults.
   *
   * @return array<string, string>
   *   The tool input.
   */
  private function input(array $overrides = []): array {
    return $overrides + [
      'team' => $this->ownTeam->uuid(),
      'name' => 'deploy-bot',
      'workspace_role' => 'contributor',
      'team_role' => 'member',
      'expires' => $this->expiry(),
      'key_label' => 'Deploy',
    ];
  }

}
