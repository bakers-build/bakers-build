<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel\Tool;

use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A provisioner renews the keys of its own bots, of no other account.
 */
#[Group('bb_api_key')]
#[RunTestsInSeparateProcesses]
final class ServiceAccountKeyToolsTest extends ProvisionerToolTestBase {

  /**
   * Issue a new key, then revoke the old one: the bot keeps only the new key.
   */
  public function testRenewsOwnBotKey(): void {
    $created = $this->outputs($this->runTool('bakers_service_account_create', [
      'team' => $this->ownTeam->uuid(),
      'name' => 'renew-bot',
      'workspace_role' => 'guest',
      'team_role' => 'reporter',
    ]));
    $bot = $this->userByUuid($created['uuid']);

    $issued = $this->outputs($this->runTool('bakers_service_account_key_issue', [
      'account' => $created['uuid'],
      'expires' => $this->expiry(),
      'label' => 'Renewed',
    ]));
    self::assertNotSame('', $issued['secret']);
    self::assertNotSame($created['client_id'], $issued['client_id']);
    self::assertSame([$created['client_id'], $issued['client_id']], $this->clientIds($bot));

    $this->outputs($this->runTool('bakers_service_account_key_revoke', [
      'account' => $created['uuid'],
      'key' => $created['client_id'],
    ]));
    self::assertSame([$issued['client_id']], $this->clientIds($bot));
  }

  /**
   * No `expires` input creates a permanent key: empty means the default date.
   */
  public function testCreatesNoPermanentKey(): void {
    $input = [
      'team' => $this->ownTeam->uuid(),
      'name' => 'dated-bot',
      'workspace_role' => 'guest',
      'team_role' => 'member',
    ];
    $created = $this->outputs($this->runTool('bakers_service_account_create', $input + ['expires' => '']));
    $account = ['account' => $created['uuid']];
    $this->outputs($this->runTool('bakers_service_account_key_issue', $account + ['expires' => '']));
    foreach (['0', 'never'] as $expires) {
      self::assertFalse($this->runTool('bakers_service_account_key_issue', $account + ['expires' => $expires])->isSuccess());
      self::assertFalse($this->runTool('bakers_service_account_create', $input + ['expires' => $expires])->isSuccess());
    }

    self::assertCount(1, $this->createdBy($this->provisioner));
    $default = gmdate('Y-m-d', $this->container->get('datetime.time')->getCurrentTime() + 90 * 86400);
    $keys = $this->outputs($this->runTool('bakers_service_account_list', []))['accounts'][0]['keys'];
    self::assertSame([$default, $default], array_column($keys, 'expires'));
  }

  /**
   * A bot an admin made, or another provisioner's bot, is out of reach.
   */
  public function testRefusesAccountsNotCreatedByCaller(): void {
    $adminMade = $this->serviceAccount('automation', $this->ownTeam);
    $other = $this->serviceAccount('other-krew', $this->foreignTeam, TRUE);
    $this->setCurrentUser($other);
    $otherTeam = $this->team('Other crew', $other);
    $theirs = $this->userByUuid($this->outputs($this->runTool('bakers_service_account_create', [
      'team' => $otherTeam->uuid(),
      'name' => 'their-bot',
      'workspace_role' => 'guest',
      'team_role' => 'member',
    ]))['uuid']);
    $this->setCurrentUser($this->provisioner);

    foreach ([$adminMade, $theirs, $this->actor] as $account) {
      $before = $this->clientIds($account);
      $refused = 'does not exist or you may not manage it';
      $this->assertFailure($this->runTool('bakers_service_account_key_issue', ['account' => $account->uuid()]), $refused);
      if ($before !== []) {
        $revoke = ['account' => $account->uuid(), 'key' => $before[0]];
        $this->assertFailure($this->runTool('bakers_service_account_key_revoke', $revoke), $refused);
      }
      self::assertSame($before, $this->clientIds($account));
    }
  }

  /**
   * A human contributor or an unflagged service account renews no bot key.
   */
  public function testRefusesCallersWithoutTheFlag(): void {
    $bot = $this->outputs($this->runTool('bakers_service_account_create', [
      'team' => $this->ownTeam->uuid(),
      'name' => 'kept-bot',
      'workspace_role' => 'guest',
      'team_role' => 'member',
    ]));
    $botUser = $this->userByUuid($bot['uuid']);
    $plain = $this->serviceAccount('plain', $this->ownTeam);
    $refused = 'does not exist or you may not manage it';

    foreach ([$this->actor, $plain] as $caller) {
      $this->setCurrentUser($caller);
      $this->assertFailure($this->runTool('bakers_service_account_key_issue', ['account' => $bot['uuid']]), $refused);
      $revoke = ['account' => $bot['uuid'], 'key' => $bot['client_id']];
      $this->assertFailure($this->runTool('bakers_service_account_key_revoke', $revoke), $refused);
      self::assertSame([$bot['client_id']], $this->clientIds($botUser));
    }
  }

  /**
   * A key of another account is not revoked through an own bot.
   */
  public function testRefusesForeignKeyOnOwnBot(): void {
    $own = $this->outputs($this->runTool('bakers_service_account_create', [
      'team' => $this->ownTeam->uuid(),
      'name' => 'own-bot',
      'workspace_role' => 'guest',
      'team_role' => 'member',
    ]));
    $adminMade = $this->serviceAccount('automation', $this->ownTeam);
    $foreignKey = $this->clientIds($adminMade)[0];

    $revoke = ['account' => $own['uuid'], 'key' => $foreignKey];
    $this->assertFailure($this->runTool('bakers_service_account_key_revoke', $revoke), 'does not exist on this service account');
    self::assertSame([$foreignKey], $this->clientIds($adminMade));
  }

  /**
   * The client IDs of the account's managed keys, oldest first.
   *
   * @return array<string>
   *   Client IDs.
   */
  private function clientIds(UserInterface $account): array {
    $ids = [];
    foreach ($this->manager()->managedConsumers($account) as $consumer) {
      $ids[(int) $consumer->id()] = (string) $consumer->get('client_id')->value;
    }
    ksort($ids);
    return array_values($ids);
  }

}
