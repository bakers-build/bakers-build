<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\og\OgMembershipInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Returns one viewable workspace with its active members.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class WorkspaceInfoToolTest extends BakersToolTestBase {

  use ForeignWorkspaceTrait;
  use FullNameFieldTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installFullNameField();
  }

  /**
   * The workspace's own values, null where none is set.
   */
  public function testReturnsWorkspaceDetails(): void {
    $expected = [
      'uuid' => $this->workspace->uuid(),
      'name' => 'tool-workspace',
      'slug' => 'tool-workspace',
      'description' => NULL,
      'vpn_login_server' => NULL,
    ];
    self::assertSame($expected, array_slice($this->info(), 0, 5));

    $this->workspace
      ->set('description', 'Bread and rolls')
      ->set('vpn_login_server', 'https://vpn.example.org')
      ->save();
    $expected['description'] = 'Bread and rolls';
    $expected['vpn_login_server'] = 'https://vpn.example.org';
    self::assertSame($expected, array_slice($this->info(), 0, 5));
  }

  /**
   * Active members of active accounts, by username, with their rank.
   */
  public function testListsActiveMembersWithRank(): void {
    // Created out of name order, so only the username sort lists bea first.
    $cem = $this->member('cem', 'guest');
    $bea = $this->member('bea', 'lead', 'Bea Berg');
    $this->member('dan', 'contributor')->block()->save();
    $eve = $this->member('eve', 'contributor');
    $this->addMembership($this->workspace, $eve)->setState(OgMembershipInterface::STATE_BLOCKED)->save();
    $fay = $this->account('fay', ['skill_user']);
    $this->addMembership($this->workspace, $fay);

    $info = $this->info();
    self::assertSame([
      [
        'uuid' => $this->actor->uuid(),
        'name' => 'actor',
        'display_name' => 'actor',
        'full_name' => NULL,
        'rank' => 'contributor',
      ],
      [
        'uuid' => $bea->uuid(),
        'name' => 'bea',
        'display_name' => 'bea',
        'full_name' => 'Bea Berg',
        'rank' => 'lead',
      ],
      [
        'uuid' => $cem->uuid(),
        'name' => 'cem',
        'display_name' => 'cem',
        'full_name' => NULL,
        'rank' => 'guest',
      ],
      [
        'uuid' => $fay->uuid(),
        'name' => 'fay',
        'display_name' => 'fay',
        'full_name' => NULL,
        'rank' => NULL,
      ],
    ], $info['members']);
    self::assertNull($info['next_offset']);
    self::assertStringNotContainsString('@', (string) json_encode($info));
  }

  /**
   * A workspace larger than one page is complete across pages.
   */
  public function testPagesAcrossMembers(): void {
    $this->member('bea', 'guest');
    $this->member('cem', 'guest');
    $first = $this->info(['limit' => 2]);
    self::assertSame(['actor', 'bea'], array_column($first['members'], 'name'));
    self::assertSame(2, $first['next_offset']);
    $second = $this->info(['limit' => 2, 'offset' => 2]);
    self::assertSame(['cem'], array_column($second['members'], 'name'));
    self::assertNull($second['next_offset']);
    $too_many = ['workspace' => $this->workspace->uuid(), 'limit' => 101];
    $this->assertFailure($this->runTool('bakers_workspace_info', $too_many), 'limit must be');
  }

  /**
   * A workspace the caller is not in is refused like an unknown one.
   */
  public function testInvisibleWorkspaceIsRefusedLikeUnknown(): void {
    $this->foreignWorkspace();
    foreach ([$this->workspace->uuid(), $this->container->get('uuid')->generate()] as $uuid) {
      $result = $this->runTool('bakers_workspace_info', ['workspace' => $uuid]);
      self::assertFalse($result->isSuccess(), $uuid);
      self::assertSame("Invalid input: Workspace $uuid does not exist or is not readable.", (string) $result->getMessage());
    }
  }

  /**
   * The tool's outputs for the actor's workspace.
   *
   * @param array<string, int> $paging
   *   The limit and offset.
   *
   * @return array<string, mixed>
   *   The outputs.
   */
  private function info(array $paging = []): array {
    return $this->outputs($this->runTool('bakers_workspace_info', ['workspace' => $this->workspace->uuid()] + $paging));
  }

  /**
   * An account with an e-mail address and a rank in the actor's workspace.
   */
  private function member(string $name, string $rank, ?string $full_name = NULL): UserInterface {
    $account = $this->account($name, ['skill_user']);
    $account->setEmail("$name@example.com")->set('field_full_name', $full_name)->save();
    $this->addMembership($this->workspace, $account, [$rank]);
    return $account;
  }

}
