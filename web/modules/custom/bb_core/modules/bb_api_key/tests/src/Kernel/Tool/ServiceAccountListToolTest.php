<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel\Tool;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A provisioner lists the bots it created, so a rerun creates nothing new.
 */
#[Group('bb_api_key')]
#[RunTestsInSeparateProcesses]
final class ServiceAccountListToolTest extends ProvisionerToolTestBase {

  /**
   * Own bots with ranks, teams and keys, no secrets; others' bots absent.
   */
  public function testListsOwnBotsOnly(): void {
    $created = $this->outputs($this->runTool('bakers_service_account_create', [
      'team' => $this->ownTeam->uuid(),
      'name' => 'Listed Bot',
      'workspace_role' => 'contributor',
      'team_role' => 'reporter',
      'expires' => $this->expiry(),
      'key_label' => 'CI',
    ]));
    $this->serviceAccount('automation', $this->ownTeam);

    $accounts = $this->outputs($this->runTool('bakers_service_account_list', []))['accounts'];

    self::assertCount(1, $accounts);
    $account = $accounts[0];
    self::assertSame($created['uuid'], $account['uuid']);
    self::assertSame($created['name'], $account['name']);
    self::assertStringStartsWith('service-listed-bot-', $account['name']);
    self::assertSame('Listed Bot', $account['display_name']);
    self::assertSame('contributor', $account['workspace_role']);
    self::assertSame([['uuid' => $this->ownTeam->uuid(), 'name' => 'Own crew', 'role' => 'reporter']], $account['teams']);
    self::assertCount(1, $account['keys']);
    self::assertSame($created['client_id'], $account['keys'][0]['client_id']);
    self::assertSame('CI', $account['keys'][0]['label']);
    self::assertSame($this->expiry(), $account['keys'][0]['expires']);
    self::assertStringNotContainsString($created['secret'], json_encode($accounts, JSON_THROW_ON_ERROR));
  }

  /**
   * A permanent key, which only an administrator issues, has no expiry date.
   */
  public function testPermanentKeyHasNullExpiry(): void {
    $bot = $this->userByUuid($this->outputs($this->runTool('bakers_service_account_create', [
      'team' => $this->ownTeam->uuid(),
      'name' => 'listed-bot',
      'workspace_role' => 'guest',
      'team_role' => 'member',
      'expires' => $this->expiry(),
    ]))['uuid']);
    $this->manager()->issueKey($bot, NULL, $this->lead, 'Permanent');

    $keys = $this->outputs($this->runTool('bakers_service_account_list', []))['accounts'][0]['keys'];
    $expires = array_column($keys, 'expires', 'label');
    ksort($expires);
    self::assertSame(['Permanent' => NULL, $bot->getAccountName() => $this->expiry()], $expires);
  }

  /**
   * An account that created nothing gets an empty list.
   */
  public function testEmptyForOthers(): void {
    $this->outputs($this->runTool('bakers_service_account_create', [
      'team' => $this->ownTeam->uuid(),
      'name' => 'hidden-bot',
      'workspace_role' => 'guest',
      'team_role' => 'member',
    ]));
    $this->setCurrentUser($this->actor);
    self::assertSame([], $this->outputs($this->runTool('bakers_service_account_list', []))['accounts']);
  }

}
