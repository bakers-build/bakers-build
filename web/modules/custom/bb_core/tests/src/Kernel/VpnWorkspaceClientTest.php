<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Config\FileStorage;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_api_key\Traits\RealOAuthTokenTrait;
use Drupal\bb_core\Access\VpnSharing;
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
      'bb_team', 'bb_project', 'bb_machine', 'bb_conductor', 'bb_ticket', 'bb_thread', 'bb_run',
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
    self::assertSame(300, (int) $client->get('access_token_expiration')->value);
    self::assertTrue((bool) $client->get('automatic_authorization')->value);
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
   * The owner's client admits members of an attached workspace, until it ends.
   */
  public function testMembersOfAnAttachedWorkspaceGetCode(): void {
    VpnConsumer::issue($this->workspace);
    $attached = $this->attached('beta');
    $guest = $this->account('guest');
    $this->addMembership($attached, $guest, ['guest']);
    $stranger = $this->account('stranger');
    $this->addMembership($this->workspace('other'), $stranger, ['lead']);

    self::assertStringStartsWith(self::CALLBACK . '?code=', $this->location($guest), 'attached');
    self::assertStringNotContainsString('code=', $this->location($stranger), 'in neither');

    $this->container->get(VpnSharing::class)->detach($attached);
    self::assertStringNotContainsString('code=', $this->location($guest), 'detached');
  }

  /**
   * An attached workspace follows its owner's address and has no client.
   */
  public function testAttachedWorkspaceFollowsItsOwner(): void {
    $attached = $this->attached('beta');
    $stored = function () use ($attached): BbWorkspaceInterface {
      $workspace = $this->container->get('entity_type.manager')->getStorage('bb_workspace')->loadUnchanged($attached->id());
      self::assertInstanceOf(BbWorkspaceInterface::class, $workspace);
      return $workspace;
    };
    $address = fn (): ?string => $stored()->get('vpn_login_server')->value;
    self::assertSame('https://vpn.acme.test', $address());

    foreach (['https://new.acme.test', NULL, 'https://vpn.acme.test'] as $server) {
      $this->workspace->set('vpn_login_server', $server)->save();
      self::assertSame($server, $address());
    }
    try {
      VpnConsumer::issue($attached);
      self::fail('an attached workspace got a client');
    }
    catch (\LogicException) {
      self::assertNull(VpnConsumer::ofWorkspace($attached));
    }

    $this->workspace->delete();
    self::assertNull($address());
    self::assertTrue($stored()->get('vpn_network')->isEmpty());
  }

  /**
   * A client ID in another case is the same client, so it admits no one more.
   */
  public function testChangedCaseIsNoWayAroundTheMembership(): void {
    VpnConsumer::issue($this->workspace);
    $client_id = 'Headscale-' . $this->workspace->uuid();
    $guest = $this->account('guest');
    $this->addMembership($this->workspace, $guest, ['guest']);
    self::assertStringContainsString('code=', $this->location($guest, ['client_id' => $client_id]), 'the lookup ignores case');

    self::assertStringNotContainsString('code=', $this->location($this->account('stranger'), ['client_id' => $client_id]));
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

    foreach (['headscale-', 'Headscale-'] as $prefix) {
      $client_id = $prefix . $this->workspace->uuid();
      self::assertStringContainsString('code=', $this->location($member, ['client_id' => $client_id]), "$client_id: the identity");
      foreach (['openid profile email bb:session', 'bb:session'] as $scopes) {
        $location = $this->location($member, ['client_id' => $client_id, 'scope' => $scopes]);
        self::assertStringNotContainsString('code=', $location, "$client_id: $scopes");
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

    [, $claims, $userinfo] = $this->signIn($dev, $secret);
    self::assertSame($dev->uuid(), $claims['sub']);
    self::assertSame('dev@example.test', $claims['email']);
    self::assertSame($dev->uuid(), $userinfo['sub']);
  }

  /**
   * The code buys a five-minute token and an ID token Headscale can verify.
   */
  public function testCodeExchangeYieldsShortTokenAndVerifiableIdentity(): void {
    $secret = VpnConsumer::issue($this->workspace);
    $dev = $this->account('dev');
    $this->addMembership($this->workspace, $dev, ['contributor']);

    [$token, $claims] = $this->signIn($dev, $secret);
    self::assertLessThanOrEqual(300, $token['expires_in']);
    self::assertArrayNotHasKey('refresh_token', $token);
    self::assertTrue($claims['email_verified']);
    // Headscale names the issuer https://DOMAIN/ and compares verbatim.
    self::assertSame($this->issuer(), $claims['iss']);
    self::assertSame('dummy-nonce', $claims['nonce'] ?? NULL);
  }

  /**
   * A client named only `headscale` belongs to no workspace.
   */
  public function testBareHeadscaleClientIsNoPrivateNetworkClient(): void {
    $this->container->get('entity_type.manager')->getStorage('consumer')->create([
      'client_id' => 'headscale',
      'label' => 'headscale',
    ])->save();
    VpnConsumer::issue($this->workspace);

    self::assertNull(VpnConsumer::requestedWorkspaceUuid('headscale'));
    self::assertSame($this->workspace->uuid(), VpnConsumer::requestedWorkspaceUuid('headscale-' . $this->workspace->uuid()));
  }

  /**
   * Only the exact callback receives a code.
   */
  public function testOtherRedirectsAreRefused(): void {
    $member = $this->memberWithClient();

    $others = [
      self::CALLBACK . '/',
      'https://evil.test/oidc/callback',
      self::CALLBACK . '?x=1',
      'http://vpn.acme.test/oidc/callback',
    ];
    foreach ($others as $redirect) {
      $location = $this->location($member, ['redirect_uri' => $redirect]);
      self::assertStringNotContainsString('code=', $location, $redirect);
      self::assertFalse(str_starts_with($location, $redirect), $redirect);
    }
    self::assertStringStartsWith(self::CALLBACK . '?code=', $this->location($member));
  }

  /**
   * An authorize request without a code challenge gets no code.
   */
  public function testAuthorizeWithoutPkceIsRefused(): void {
    $member = $this->memberWithClient();

    $location = $this->location($member, ['code_challenge' => NULL, 'code_challenge_method' => NULL]);

    self::assertStringNotContainsString('code=', $location);
  }

  /**
   * Only a signed-in person's valid S256 authorize request keeps a nonce.
   *
   * Anonymous requests cannot fill the store.
   */
  public function testNonceIsKeptOnlyForSignedInValidChallenges(): void {
    $member = $this->memberWithClient();
    $store = $this->container->get('keyvalue.expirable')->get('bb_core.oidc_nonce');

    $this->location(User::getAnonymousUser());
    self::assertSame([], $store->getAll(), 'anonymous');

    $this->location($member, ['code_challenge' => str_repeat('x', 200)]);
    self::assertSame([], $store->getAll(), 'malformed challenge');

    $this->location($member);
    self::assertCount(1, $store->getAll());
  }

  /**
   * Headscale finds the issuer through the OIDC discovery document.
   */
  public function testDiscoveryServesOpenidConfiguration(): void {
    $response = $this->handle(Request::create('/.well-known/openid-configuration'));

    self::assertSame(200, $response->getStatusCode());
    $document = Json::decode((string) $response->getContent());
    foreach (['issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $key) {
      self::assertArrayHasKey($key, $document);
    }
    self::assertContains('S256', $document['code_challenge_methods_supported'] ?? []);
    self::assertSame($this->issuer(), $document['issuer']);
  }

  /**
   * Issues the client and returns a member who may sign in with it.
   */
  private function memberWithClient(): UserInterface {
    VpnConsumer::issue($this->workspace);
    $member = $this->account('member');
    $this->addMembership($this->workspace, $member, ['contributor']);
    return $member;
  }

  /**
   * Signs a person in to the workspace's network.
   *
   * @return array{array<string, mixed>, array<string, mixed>, array<string, mixed>}
   *   The token response, the ID token's claims and the userinfo.
   */
  private function signIn(UserInterface $account, string $secret): array {
    parse_str((string) parse_url($this->location($account), PHP_URL_QUERY), $query);
    // The id_token library reads the host from PHP globals.
    $_SERVER['HTTP_HOST'] = 'localhost';
    $response = $this->handle(Request::create('/oauth/token', 'POST', [
      'grant_type' => 'authorization_code',
      'client_id' => 'headscale-' . $this->workspace->uuid(),
      'client_secret' => $secret,
      'redirect_uri' => self::CALLBACK,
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
    return [$token, $claims, Json::decode((string) $response->getContent())];
  }

  /**
   * Where the authorize request sends a person; '' when refused.
   *
   * @param \Drupal\user\UserInterface $account
   *   Who asks.
   * @param array<string, string|null> $override
   *   Parameters replacing Headscale's; NULL drops one.
   */
  private function location(UserInterface $account, array $override = []): string {
    $this->container->get('current_user')->setAccount($account);
    $query = array_filter($override + [
      'response_type' => 'code',
      'client_id' => 'headscale-' . $this->workspace->uuid(),
      'redirect_uri' => self::CALLBACK,
      'scope' => 'openid profile email',
      'state' => 'dummy-state',
      'nonce' => 'dummy-nonce',
      'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier(), TRUE)), '+/', '-_'), '='),
      'code_challenge_method' => 'S256',
    ], static fn (?string $value): bool => $value !== NULL);
    try {
      // Uncaught: the themed 403 page needs the installed theme.
      $response = $this->container->get('http_kernel')->handle(Request::create('/oauth/authorize', 'GET', $query), HttpKernelInterface::MAIN_REQUEST, FALSE);
    }
    catch (AccessDeniedHttpException) {
      return '';
    }
    return (string) $response->headers->get('Location');
  }

  /**
   * The issuer Headscale's config names: https://DOMAIN/.
   */
  private function issuer(): string {
    return 'https://' . Request::create('/')->getHost() . '/';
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
   * Creates a workspace attached to the network of the workspace under test.
   */
  private function attached(string $slug): BbWorkspaceInterface {
    $attached = $this->workspace($slug);
    $attached->set('vpn_login_server', NULL)->save();
    // Any account: only the sync endpoint asks who it is.
    $sync_account = $this->account('sync');
    $this->workspace->set('vpn_sync_account', $sync_account->id())->save();
    $this->addMembership($attached, $sync_account, ['guest']);
    $sharing = $this->container->get(VpnSharing::class);
    $sharing->attach($attached, $sharing->invite($this->workspace, $slug));
    return $attached;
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
