<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\JsonApi;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_core\Kernel\WorkspaceReadScopeTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Workspace members read the VPN login server over JSON:API, outsiders do not.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class WorkspaceLoginServerTest extends KernelTestBase {

  use WorkspaceReadScopeTestTrait;

  private const COLLECTION = '/jsonapi/bb_workspace/bb_workspace';

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'field', 'options', 'text', 'filter', 'link', 'entity',
    'og', 'state_machine', 'search_api', 'search_api_db', 'file', 'image',
    'serialization', 'jsonapi', 'bb_core',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('search_api_task');
    $this->installSchema('search_api', ['search_api_item']);
    $this->installReadScopeEnvironment();
    $this->installConfig(['search_api']);
    $this->container->get('config.installer')
      ->installOptionalConfig(NULL, ['module' => 'bb_core']);
    $this->buildTwoWorkspaceWorld();
  }

  /**
   * A member of any rank reads the stored address, or null when none is set.
   */
  #[TestWith(['guest'])]
  #[TestWith(['contributor'])]
  #[TestWith(['lead'])]
  public function testMemberReadsLoginServer(string $rank): void {
    $reader = $this->createAccount('reader');
    $workspace = $this->fixture('a', 'bb_workspace');
    $this->addMembership($workspace, $reader, [$rank]);

    self::assertNull($this->readLoginServer($reader));
    $workspace->set('vpn_login_server', 'https://vpn.example.org')->save();
    self::assertSame('https://vpn.example.org', $this->readLoginServer($reader));
  }

  /**
   * Nobody learns whose network it is, nor which account syncs it.
   *
   * Hiding the fields from the workspace's own answer is not enough: filters
   * and relationship routes reach them by name.
   */
  #[TestWith(['guest'])]
  #[TestWith(['lead'])]
  public function testSharingIsNotExposed(string $rank): void {
    $reader = $this->createAccount('reader');
    $workspace = $this->fixture('a', 'bb_workspace');
    $this->addMembership($workspace, $reader, [$rank]);
    $network = $this->fixture('b', 'bb_workspace');
    $sync_account = $this->createAccount('sync-account');
    $workspace->set('vpn_network', $network->id())->set('vpn_sync_account', $sync_account->id())->save();
    $single = self::COLLECTION . '/' . $workspace->uuid();
    $filter = static fn (string $path, string $value): string => self::COLLECTION . '?' . http_build_query([
      'filter' => ['probe' => ['condition' => ['path' => $path, 'operator' => 'STARTS_WITH', 'value' => $value]]],
    ]);

    $response = $this->get($single, $reader);
    self::assertSame(200, $response->getStatusCode());
    $body = (string) $response->getContent();
    self::assertStringContainsString('vpn_login_server', $body);
    self::assertStringNotContainsString('vpn_network', $body);
    self::assertStringNotContainsString('vpn_sync_account', $body);
    self::assertStringNotContainsString((string) $network->uuid(), $body);

    // Proves the filter itself works, so a refusal below is about the field.
    self::assertSame(200, $this->get($filter('name', (string) $workspace->label()), $reader)->getStatusCode());

    $refused = [
      'matching network name' => $filter('vpn_network.name', (string) $network->label()),
      'other network name' => $filter('vpn_network.name', 'no such workspace'),
      'sync account name' => $filter('vpn_sync_account.name', 'sync'),
      'network relationship' => $single . '/relationships/vpn_network',
      'network' => $single . '/vpn_network',
      'sync account relationship' => $single . '/relationships/vpn_sync_account',
      'sync account' => $single . '/vpn_sync_account',
    ];
    foreach ($refused as $what => $path) {
      $response = $this->get($path, $reader);
      self::assertContains($response->getStatusCode(), [403, 404], $what);
      self::assertStringNotContainsString((string) $network->uuid(), (string) $response->getContent(), $what);
      self::assertStringNotContainsString((string) $sync_account->uuid(), (string) $response->getContent(), $what);
    }
  }

  /**
   * An outsider gets neither the workspace nor its address.
   */
  public function testOutsiderReadsNothing(): void {
    $workspace = $this->fixture('a', 'bb_workspace');
    $workspace->set('vpn_login_server', 'https://vpn.example.org')->save();
    $other = $this->createAccount('other-lead');
    $this->addMembership($this->fixture('b', 'bb_workspace'), $other, ['lead']);
    $outsiders = [
      'lead of another workspace' => [$other, [$this->fixture('b', 'bb_workspace')->uuid()]],
      'no membership' => [$this->createAccount('no-bakery'), []],
      'anonymous' => [new AnonymousUserSession(), []],
    ];

    foreach ($outsiders as $who => [$account, $listed]) {
      $single = $this->get(self::COLLECTION . '/' . $workspace->uuid(), $account);
      self::assertSame(403, $single->getStatusCode(), $who);
      self::assertStringNotContainsString('vpn.example.org', (string) $single->getContent(), $who);

      $list = $this->get(self::COLLECTION, $account);
      self::assertSame(200, $list->getStatusCode(), $who);
      self::assertSame($listed, array_column(json_decode((string) $list->getContent(), TRUE)['data'], 'id'), $who);
      self::assertStringNotContainsString('vpn.example.org', (string) $list->getContent(), $who);
    }
  }

  /**
   * Workspace A's login server as the account reads it.
   */
  private function readLoginServer(AccountInterface $account): ?string {
    $response = $this->get(self::COLLECTION . '/' . $this->fixture('a', 'bb_workspace')->uuid(), $account);
    self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $attributes = json_decode((string) $response->getContent(), TRUE)['data']['attributes'];
    self::assertArrayHasKey('vpn_login_server', $attributes);
    return $attributes['vpn_login_server'];
  }

  /**
   * A complete GET request cycle as the account.
   */
  private function get(string $path, AccountInterface $account): Response {
    $this->container->get('current_user')->setAccount($account);
    $this->container->get('bb_core.workspace_read_scope')->reset();
    $request = Request::create($path);
    $request->headers->set('Accept', 'application/vnd.api+json');
    $kernel = $this->container->get('http_kernel');
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    return $response;
  }

}
