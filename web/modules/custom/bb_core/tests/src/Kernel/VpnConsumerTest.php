<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_api_key\Traits\RealOAuthTokenTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\bb_core\Install\VpnConsumer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The private network's Headscale signs people in through bakers (OIDC).
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class VpnConsumerTest extends KernelTestBase {

  use RealOAuthTokenTrait;
  use UserCreationTrait;

  private const DOMAIN = 'vpn.example.test';

  private const SECRET = 'dummy-oidc-secret';

  private const CALLBACK = 'https://vpn.example.test/oidc/callback';

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'serialization', 'options', 'image', 'file',
    'text', 'link', 'filter', 'state_machine',
    'consumers', 'simple_oauth',
    'simple_oauth_21', 'simple_oauth_server_metadata', 'simple_oauth_pkce',
    'bb_core',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('consumer');
    $this->installEntitySchema('oauth2_token');
    $this->installSchema('user', ['users_data']);
    // bb_core's request handling looks up workspaces on every page.
    $this->installEntitySchema('bb_workspace');
    $this->installConfig(['user', 'simple_oauth', 'simple_oauth_server_metadata', 'simple_oauth_pkce']);
    $this->enableRealTokenSigning();
    // Uid 1 bypasses access checks; spend it on a throwaway account.
    $this->createUser();
  }

  /**
   * The client is confidential, needs PKCE and lives five minutes.
   */
  public function testEnsureCreatesTheHeadscaleClient(): void {
    VpnConsumer::ensure(self::DOMAIN, self::SECRET);

    $consumer = $this->consumer();
    self::assertTrue((bool) $consumer->get('confidential')->value);
    self::assertTrue((bool) $consumer->get('pkce')->value);
    self::assertSame(['authorization_code'], array_column($consumer->get('grant_types')->getValue(), 'value'));
    self::assertSame(300, (int) $consumer->get('access_token_expiration')->value);
    self::assertSame([self::CALLBACK], array_column($consumer->get('redirect')->getValue(), 'value'));
    self::assertTrue((bool) $consumer->get('automatic_authorization')->value);
    self::assertTrue($this->container->get('password')->check(self::SECRET, (string) $consumer->get('secret')->value));
  }

  /**
   * A second deploy with another domain and secret updates the one client.
   */
  public function testEnsureTwiceUpdatesInPlace(): void {
    VpnConsumer::ensure('old.example.test', 'old-secret');
    VpnConsumer::ensure(self::DOMAIN, self::SECRET);

    $consumer = $this->consumer();
    self::assertSame([self::CALLBACK], array_column($consumer->get('redirect')->getValue(), 'value'));
    self::assertTrue($this->container->get('password')->check(self::SECRET, (string) $consumer->get('secret')->value));
  }

  /**
   * Only the exact callback receives a code.
   */
  public function testOtherRedirectsAreRefused(): void {
    VpnConsumer::ensure(self::DOMAIN, self::SECRET);
    $this->setCurrentUser($this->createUser(['grant simple_oauth codes']));

    $others = [
      self::CALLBACK . '/',
      'https://evil.test/oidc/callback',
      self::CALLBACK . '?x=1',
      'http://vpn.example.test/oidc/callback',
    ];
    foreach ($others as $redirect) {
      $response = $this->authorize(['redirect_uri' => $redirect]);
      self::assertStringNotContainsString('code=', (string) $response->headers->get('Location'), $redirect);
      self::assertFalse(str_starts_with((string) $response->headers->get('Location'), $redirect), $redirect);
    }
    $response = $this->authorize([]);
    self::assertStringStartsWith(self::CALLBACK . '?code=', (string) $response->headers->get('Location'));
  }

  /**
   * An authorize request without a code challenge gets no code.
   */
  public function testAuthorizeWithoutPkceIsRefused(): void {
    VpnConsumer::ensure(self::DOMAIN, self::SECRET);
    $this->setCurrentUser($this->createUser(['grant simple_oauth codes']));

    $response = $this->authorize(['code_challenge' => NULL, 'code_challenge_method' => NULL]);

    self::assertStringNotContainsString('code=', (string) $response->headers->get('Location'));
  }

  /**
   * The code exchange returns an ID token naming the account's email.
   *
   * It carries the authorize request's nonce, which Headscale verifies.
   */
  public function testCodeExchangeYieldsIdTokenWithEmail(): void {
    VpnConsumer::ensure(self::DOMAIN, self::SECRET);
    $account = $this->createUser(['grant simple_oauth codes'], 'north-lead');
    $account->setEmail('north-lead@example.test')->save();
    $this->setCurrentUser($account);

    $location = (string) $this->authorize([])->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    self::assertIsString($query['code'] ?? NULL, $location);

    // The id_token library reads the host from PHP globals.
    $_SERVER['HTTP_HOST'] = 'localhost';
    $response = $this->handle(Request::create('/oauth/token', 'POST', [
      'grant_type' => 'authorization_code',
      'client_id' => VpnConsumer::CLIENT_ID,
      'client_secret' => self::SECRET,
      'redirect_uri' => self::CALLBACK,
      'code' => $query['code'],
      'code_verifier' => $this->verifier(),
    ]));
    self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $token = Json::decode((string) $response->getContent());
    self::assertLessThanOrEqual(300, $token['expires_in']);
    self::assertArrayNotHasKey('refresh_token', $token);
    self::assertIsString($token['id_token'] ?? NULL);
    $claims = Json::decode(base64_decode(strtr(explode('.', $token['id_token'])[1], '-_', '+/')));
    self::assertSame('north-lead@example.test', $claims['email']);
    self::assertTrue($claims['email_verified']);
    // Headscale names the issuer https://DOMAIN/ and compares verbatim.
    self::assertSame($this->issuer(), $claims['iss']);
    self::assertSame('dummy-nonce', $claims['nonce'] ?? NULL);
  }

  /**
   * Only a signed-in person's valid S256 authorize request keeps a nonce.
   *
   * Anonymous requests cannot fill the store.
   */
  public function testNonceIsKeptOnlyForSignedInValidChallenges(): void {
    VpnConsumer::ensure(self::DOMAIN, self::SECRET);
    $store = $this->container->get('keyvalue.expirable')->get('bb_core.oidc_nonce');

    $this->authorize([]);
    self::assertSame([], $store->getAll(), 'anonymous');

    $this->setCurrentUser($this->createUser(['grant simple_oauth codes']));
    $this->authorize(['code_challenge' => str_repeat('x', 200)]);
    self::assertSame([], $store->getAll(), 'malformed challenge');

    $this->authorize([]);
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
   * The one Headscale consumer.
   */
  private function consumer(): ContentEntityInterface {
    $consumers = $this->container->get('entity_type.manager')->getStorage('consumer')
      ->loadByProperties(['client_id' => VpnConsumer::CLIENT_ID]);
    self::assertCount(1, $consumers);
    $consumer = reset($consumers);
    self::assertInstanceOf(ContentEntityInterface::class, $consumer);
    return $consumer;
  }

  /**
   * GET /oauth/authorize as Headscale sends it; NULL drops a parameter.
   *
   * @param array<string, string|null> $override
   *   Parameters replacing Headscale's.
   */
  private function authorize(array $override): Response {
    $query = array_filter($override + [
      'response_type' => 'code',
      'client_id' => VpnConsumer::CLIENT_ID,
      'redirect_uri' => self::CALLBACK,
      'scope' => 'openid profile email',
      'state' => 'dummy-state',
      'nonce' => 'dummy-nonce',
      'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier(), TRUE)), '+/', '-_'), '='),
      'code_challenge_method' => 'S256',
    ], static fn (?string $value): bool => $value !== NULL);
    return $this->handle(Request::create('/oauth/authorize', 'GET', $query));
  }

  /**
   * The issuer as the compose config names it: https://DOMAIN/.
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

}
