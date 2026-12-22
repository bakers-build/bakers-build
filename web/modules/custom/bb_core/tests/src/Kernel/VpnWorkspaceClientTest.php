<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Config\FileStorage;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_api_key\Traits\RealOAuthTokenTrait;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Install\VpnConsumer;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A workspace's own Headscale signs in that workspace's members, by UUID.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class VpnWorkspaceClientTest extends KernelTestBase {

  use OgScopeFixtureTrait;
  use RealOAuthTokenTrait;

  private const CALLBACK = 'https://vpn.acme.test/oidc/callback';

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'serialization', 'options', 'image', 'file',
    'text', 'link', 'filter', 'field', 'state_machine', 'entity', 'og',
    'consumers', 'simple_oauth', 'bb_oauth_device',
    'simple_oauth_21', 'simple_oauth_server_metadata', 'simple_oauth_pkce',
    'bb_core',
  ];

  /**
   * The workspace with its own login server.
   */
  private BbWorkspaceInterface $workspace;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $types = [
      'user', 'og_membership', 'consumer', 'oauth2_token', 'bb_workspace', 'bb_group',
      'bb_team', 'bb_project', 'bb_machine', 'bb_conductor', 'bb_ticket', 'bb_run',
    ];
    foreach ($types as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user', 'simple_oauth', 'simple_oauth_server_metadata', 'simple_oauth_pkce']);
    $this->installOgScopeFixture();
    Role::load('authenticated')?->grantPermissions(['grant simple_oauth codes'])->save();
    $this->enableRealTokenSigning();
    // Uid 1 bypasses every check, so it stays out of the actors.
    $this->account('root');
    $this->workspace = $this->workspace('acme');
  }

  /**
   * The client is the workspace's own and sends people to its login server.
   */
  public function testIssueCreatesOneClientPerWorkspace(): void {
    $secret = VpnConsumer::issue($this->workspace);
    VpnConsumer::issue($this->workspace('other'));

    $client = $this->client();
    self::assertSame('headscale-' . $this->workspace->uuid(), $client->get('client_id')->value);
    self::assertSame([self::CALLBACK], array_column($client->get('redirect')->getValue(), 'value'));
    self::assertTrue((bool) $client->get('confidential')->value);
    self::assertTrue((bool) $client->get('pkce')->value);
    self::assertSame(['authorization_code'], array_column($client->get('grant_types')->getValue(), 'value'));
    self::assertGreaterThanOrEqual(32, strlen($secret));
    self::assertTrue($this->accepts($client, $secret));
  }

  /**
   * Replacing keeps the one client; only the new secret works.
   */
  public function testReplacingEndsTheOldSecret(): void {
    $old = VpnConsumer::issue($this->workspace);
    $id = $this->client()->id();
    $new = VpnConsumer::issue($this->workspace);

    self::assertSame($id, $this->client()->id());
    self::assertFalse($this->accepts($this->client(), $old));
    self::assertTrue($this->accepts($this->client(), $new));
  }

  /**
   * The client goes with its login server and its workspace.
   */
  public function testTheClientEndsWithItsLoginServerOrWorkspace(): void {
    VpnConsumer::issue($this->workspace);
    $this->workspace->set('name', 'Renamed')->save();
    self::assertNotNull(VpnConsumer::ofWorkspace($this->workspace), 'an unrelated change');

    $this->workspace->set('vpn_login_server', 'https://new.acme.test')->save();
    self::assertNull(VpnConsumer::ofWorkspace($this->workspace), 'another login server');

    VpnConsumer::issue($this->workspace);
    $this->workspace->set('vpn_login_server', NULL)->save();
    self::assertNull(VpnConsumer::ofWorkspace($this->workspace), 'no login server');

    $this->workspace->set('vpn_login_server', 'https://vpn.acme.test')->save();
    VpnConsumer::issue($this->workspace);
    $this->workspace->delete();
    self::assertNull(VpnConsumer::ofWorkspace($this->workspace), 'a deleted workspace');
  }

  /**
   * Without a login server there is nothing to sign in to.
   */
  public function testNoClientWithoutLoginServer(): void {
    $this->workspace->set('vpn_login_server', NULL)->save();
    $this->expectException(\LogicException::class);
    VpnConsumer::issue($this->workspace);
  }

  /**
   * Members of any rank get a code; everyone else gets none.
   */
  public function testOnlyActiveMembersGetCode(): void {
    VpnConsumer::issue($this->workspace);
    $guest = $this->account('guest');
    $membership = $this->addMembership($this->workspace, $guest, ['guest']);
    self::assertStringStartsWith(self::CALLBACK . '?code=', $this->location($guest), 'a guest');

    $membership->setState('blocked')->save();
    self::assertStringNotContainsString('code=', $this->location($guest), 'a blocked membership');

    $stranger = $this->account('stranger');
    $this->addMembership($this->workspace('other'), $stranger, ['lead']);
    self::assertStringNotContainsString('code=', $this->location($stranger), 'another workspace');
  }

  /**
   * A client ID in another case is the same client, so it admits no one more.
   */
  public function testChangedCaseIsNoWayAroundTheMembership(): void {
    VpnConsumer::issue($this->workspace);
    $client_id = 'Headscale-' . $this->workspace->uuid();
    $guest = $this->account('guest');
    $this->addMembership($this->workspace, $guest, ['guest']);
    self::assertStringContainsString('code=', $this->location($guest, $client_id), 'the lookup ignores case');

    self::assertStringNotContainsString('code=', $this->location($this->account('stranger'), $client_id));
  }

  /**
   * A Headscale learns who signs in; it gets no session to act as them.
   */
  public function testNoClientGetsScopeBeyondTheIdentity(): void {
    $scope = (new FileStorage(dirname($this->root) . '/config/sync'))->read('simple_oauth.oauth2_scope.bb_session');
    self::assertIsArray($scope);
    Oauth2Scope::create($scope)->save();
    $member = $this->account('member');
    $this->addMembership($this->workspace, $member, ['contributor']);
    VpnConsumer::issue($this->workspace);
    VpnConsumer::ensure('vpn.server.test', 'dummy-server-secret');

    $clients = [
      'headscale-' . $this->workspace->uuid() => self::CALLBACK,
      'headscale' => 'https://vpn.server.test/oidc/callback',
      'Headscale' => 'https://vpn.server.test/oidc/callback',
    ];
    foreach ($clients as $client_id => $callback) {
      self::assertStringContainsString('code=', $this->location($member, $client_id, $callback), "$client_id: the identity");
      foreach (['openid profile email bb:session', 'bb:session'] as $scopes) {
        self::assertStringNotContainsString('code=', $this->location($member, $client_id, $callback, $scopes), "$client_id: $scopes");
      }
    }
  }

  /**
   * The workspace's client names the person by UUID, in token and userinfo.
   */
  public function testSubjectIsTheUuid(): void {
    $secret = VpnConsumer::issue($this->workspace);
    $dev = $this->account('dev');
    $this->addMembership($this->workspace, $dev, ['contributor']);

    [$claims, $userinfo] = $this->signIn($dev, (string) $this->client()->get('client_id')->value, $secret, self::CALLBACK);
    self::assertSame($dev->uuid(), $claims['sub']);
    self::assertSame('dev@example.test', $claims['email']);
    self::assertSame($dev->uuid(), $userinfo['sub']);
  }

  /**
   * The server's own client admits everyone and keeps its numeric subject.
   */
  public function testTheServersOwnClientIsUnchanged(): void {
    VpnConsumer::ensure('vpn.server.test', 'dummy-server-secret');
    $dev = $this->account('dev');

    [$claims, $userinfo] = $this->signIn($dev, VpnConsumer::CLIENT_ID, 'dummy-server-secret', 'https://vpn.server.test/oidc/callback');
    self::assertSame((string) $dev->id(), $claims['sub']);
    self::assertSame((string) $dev->id(), (string) $userinfo['sub']);
  }

  /**
   * Signs a person in; returns the ID token's claims and the userinfo.
   *
   * @return array{array<string, mixed>, array<string, mixed>}
   *   Both claim sets.
   */
  private function signIn(UserInterface $account, string $client_id, string $secret, string $callback): array {
    parse_str((string) parse_url($this->location($account, $client_id, $callback), PHP_URL_QUERY), $query);
    // The id_token library reads the host from PHP globals.
    $_SERVER['HTTP_HOST'] = 'localhost';
    $response = $this->handle(Request::create('/oauth/token', 'POST', [
      'grant_type' => 'authorization_code',
      'client_id' => $client_id,
      'client_secret' => $secret,
      'redirect_uri' => $callback,
      'code' => $query['code'] ?? '',
      'code_verifier' => $this->verifier(),
    ]));
    self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $token = Json::decode((string) $response->getContent());
    $claims = Json::decode((string) base64_decode(strtr(explode('.', $token['id_token'])[1], '-_', '+/'), TRUE));

    $this->container->get('current_user')->setAccount(User::getAnonymousUser());
    $request = Request::create('/oauth/userinfo');
    $request->headers->set('Authorization', 'Bearer ' . $token['access_token']);
    $response = $this->handle($request);
    self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    return [$claims, Json::decode((string) $response->getContent())];
  }

  /**
   * Where the authorize request sends a signed-in person; '' when refused.
   */
  private function location(UserInterface $account, ?string $client_id = NULL, string $callback = self::CALLBACK, string $scope = 'openid profile email'): string {
    $this->container->get('current_user')->setAccount($account);
    $request = Request::create('/oauth/authorize', 'GET', [
      'response_type' => 'code',
      'client_id' => $client_id ?? 'headscale-' . $this->workspace->uuid(),
      'redirect_uri' => $callback,
      'scope' => $scope,
      'state' => 'dummy-state',
      'nonce' => 'dummy-nonce',
      'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier(), TRUE)), '+/', '-_'), '='),
      'code_challenge_method' => 'S256',
    ]);
    try {
      // Uncaught: the themed 403 page needs the installed theme.
      $response = $this->container->get('http_kernel')->handle($request, HttpKernelInterface::MAIN_REQUEST, FALSE);
    }
    catch (AccessDeniedHttpException) {
      return '';
    }
    return (string) $response->headers->get('Location');
  }

  /**
   * A fixed PKCE verifier.
   */
  private function verifier(): string {
    return str_repeat('v', 64);
  }

  /**
   * Handles a request through the in-process HTTP kernel.
   */
  private function handle(Request $request): Response {
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * The workspace's client.
   */
  private function client(): ContentEntityInterface {
    $client = VpnConsumer::ofWorkspace($this->workspace);
    self::assertInstanceOf(ContentEntityInterface::class, $client);
    return $client;
  }

  /**
   * Whether a client accepts a secret.
   */
  private function accepts(ContentEntityInterface $client, string $secret): bool {
    return $this->container->get('password')->check($secret, (string) $client->get('secret')->value);
  }

  /**
   * Creates a workspace with its own login server.
   */
  private function workspace(string $slug): BbWorkspaceInterface {
    $workspace = $this->container->get('entity_type.manager')->getStorage('bb_workspace')->create([
      'name' => $slug,
      'slug' => $slug,
      'vpn_login_server' => "https://vpn.$slug.test",
    ]);
    self::assertInstanceOf(BbWorkspaceInterface::class, $workspace);
    $workspace->save();
    return $workspace;
  }

  /**
   * Creates an active account.
   */
  private function account(string $name): UserInterface {
    $account = User::create(['name' => $name, 'mail' => "$name@example.test", 'status' => 1]);
    $account->save();
    return $account;
  }

}
