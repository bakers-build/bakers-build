<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_oauth_device\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\bb_oauth_device\Form\DeviceVerificationForm;
use Drupal\consumers\Entity\Consumer;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Entity\Oauth2Token;
use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A site with one public device client, and the steps of a device sign-in.
 */
abstract class DeviceFlowTestBase extends EntityKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'file',
    'image',
    'options',
    'serialization',
    'consumers',
    'simple_oauth',
    'bb_oauth_device',
  ];

  /**
   * The public consumer declaring the device grant.
   */
  protected Consumer $consumer;

  /**
   * The in-process HTTP kernel `simple_oauth`'s own Kernel tests use.
   */
  protected HttpKernelInterface $httpKernel;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('consumer');
    $this->installEntitySchema('oauth2_token');
    $this->installConfig(['user', 'simple_oauth']);
    // The verification page renders bb_theme components.
    $this->container->get('theme_installer')->install(['bb_theme']);
    $this->config('system.theme')->set('default', 'bb_theme')->save();

    $this->httpKernel = $this->container->get('http_kernel');

    // simple_oauth needs a key pair before any grant can mint.
    $this->setUpKeys();

    // The URN-keyed grant_types block is otherwise a single point of failure
    // no test can see: ScopeRepository::finalizeScopes() only iterates a
    // consumer's own scopes, so a scope-less consumer (as this fixture was
    // before I-5) never reaches the code that reads the block at all.
    $scope = Oauth2Scope::create([
      'name' => 'test:device',
      'description' => 'Test device scope',
      'grant_types' => [
        'urn:ietf:params:oauth:grant-type:device_code' => [
          'status' => TRUE,
          'description' => 'Test device scope device_code',
        ],
        // ScopeRepository::finalizeScopes() re-checks the scope against the
        // running grant on every refresh, so a refresh needs its own block.
        'refresh_token' => [
          'status' => TRUE,
          'description' => 'Test device scope refresh_token',
        ],
      ],
      'umbrella' => FALSE,
    ]);
    $scope->save();

    $this->consumer = Consumer::create([
      'client_id' => 'device-functional',
      'label' => 'Device functional client',
      'confidential' => FALSE,
      'grant_types' => ['device_code'],
      'access_token_expiration' => 300,
      'scopes' => [$scope->id()],
    ]);
    $this->consumer->save();
  }

  /**
   * A page's text with HTML entities decoded, tags kept for line context.
   */
  protected function textOf(string $html): string {
    return html_entity_decode($html, ENT_QUOTES | ENT_HTML5);
  }

  /**
   * Posts a device authorization request the way the CLI does.
   */
  protected function requestDeviceAuthorization(array $extra_params = []): array {
    $extra_params += ['client_id' => 'device-functional'];
    $response = $this->httpKernel->handle(Request::create('/oauth/device_authorization', 'POST', $extra_params));
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

    return Json::decode((string) $response->getContent());
  }

  /**
   * Polls the token endpoint and returns the decoded success body.
   */
  protected function poll(string $deviceCode, string $clientId = 'device-functional'): array {
    $response = $this->httpKernel->handle(Request::create('/oauth/token', 'POST', [
      'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
      'device_code' => $deviceCode,
      'client_id' => $clientId,
    ]));
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

    return Json::decode((string) $response->getContent());
  }

  /**
   * Creates a public consumer holding the device scope.
   */
  protected function createDeviceConsumer(string $clientId, array $grantTypes, ?int $refreshTokenExpiration): void {
    Consumer::create([
      'client_id' => $clientId,
      'label' => $clientId,
      'confidential' => FALSE,
      'grant_types' => $grantTypes,
      'access_token_expiration' => 300,
      'refresh_token_expiration' => $refreshTokenExpiration,
      'scopes' => $this->consumer->get('scopes')->getValue(),
    ])->save();
  }

  /**
   * Runs a confirmed device sign-in and returns the token response.
   */
  protected function signInWithDevice(string $clientId): array {
    $body = $this->requestDeviceAuthorization(['client_id' => $clientId]);
    $user = $this->drupalCreateUser(['grant simple_oauth codes']);
    $this->assertInstanceOf(User::class, $user);
    $this->setCurrentUser($user);
    $this->submitVerificationForm($body['user_code'], 'confirm');

    return $this->poll($body['device_code'], $clientId);
  }

  /**
   * Loads the most recently issued token of a bundle.
   */
  protected function latestToken(string $bundle): Oauth2Token {
    $storage = \Drupal::entityTypeManager()->getStorage('oauth2_token');
    $storage->resetCache();
    $tokens = $storage->loadByProperties(['bundle' => $bundle]);
    $this->assertNotEmpty($tokens);
    ksort($tokens);
    $token = end($tokens);
    $this->assertInstanceOf(Oauth2Token::class, $token);

    return $token;
  }

  /**
   * Loads the most recently issued access token.
   */
  protected function latestAccessToken(): Oauth2Token {
    return $this->latestToken('access_token');
  }

  /**
   * Returns the expiry timestamp of the most recently issued refresh token.
   */
  protected function latestRefreshTokenExpiry(): int {
    return (int) $this->latestToken('refresh_token')->get('expire')->value;
  }

  /**
   * Polls the token endpoint and returns the OAuth error code it answered.
   */
  protected function pollError(string $deviceCode): string {
    $response = $this->httpKernel->handle(Request::create('/oauth/token', 'POST', [
      'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
      'device_code' => $deviceCode,
      'client_id' => 'device-functional',
    ]));

    return Json::decode((string) $response->getContent())['error'] ?? '';
  }

  /**
   * Submits `DeviceVerificationForm` the way a browser posting it would.
   *
   * Pushes a request carrying the query string `buildForm()` reads its
   * prefill from, then drives `FormBuilder` directly instead of scraping
   * `form_build_id`/`form_token` out of rendered HTML — the module logic
   * under test is validate/submit, not Drupal core's own form-cache
   * machinery. Returns the rendered status messages, so a caller can assert
   * on a validation error.
   *
   * @param string $userCode
   *   The device user code the human typed.
   * @param string $decision
   *   Either 'confirm' or 'deny', the name of the button to trigger.
   * @param string|null $linkCode
   *   The code the opened link carries, when it differs from the typed one.
   */
  protected function submitVerificationForm(string $userCode, string $decision, ?string $linkCode = NULL): string {
    $request = Request::create('/oauth/device', 'GET', ['user_code' => $linkCode ?? $userCode]);
    $this->container->get('request_stack')->push($request);
    try {
      // FormBuilder::submitForm() immediately overwrites user input with
      // getValues() (`$form_state->setUserInput($form_state->getValues())`),
      // so the raw submission has to go through setValues(), not
      // setUserInput() — anything set the other way is discarded before
      // doBuildForm() ever runs. `_triggering_element_name` is FormBuilder's
      // own scripted-submission key (elementTriggeredScriptedSubmission());
      // form_id/form_token must ride along too, an authenticated form
      // carries #token and doBuildForm() wipes all input when it's missing.
      $form_id = 'bb_oauth_device_verify';
      $form_state = (new FormState())->setValues([
        'user_code' => $userCode,
        '_triggering_element_name' => $decision,
        'form_id' => $form_id,
        'form_token' => $this->container->get('csrf_token')->get($form_id),
      ]);
      $this->container->get('form_builder')->submitForm(DeviceVerificationForm::class, $form_state);
      $messages = $this->container->get('messenger')->all();
      $this->container->get('messenger')->deleteAll();

      return implode(' ', array_map('strval', array_merge(...array_values($messages ?: [[]]))));
    }
    finally {
      $this->container->get('request_stack')->pop();
    }
  }

  /**
   * Generates and configures the OAuth key pair.
   */
  protected function setUpKeys(): void {
    // openssl_pkey_export_to_file() cannot write through a stream wrapper
    // (a PHP limitation, not a Drupal one), and KernelTestBase's
    // `$this->siteDirectory` is a vfsStream URI — export to a PEM string
    // with openssl_pkey_export() instead and write that with
    // file_put_contents(), which vfsStream does support.
    $path = $this->siteDirectory . '/oauth';
    mkdir($path, 0775, TRUE);
    $private = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if ($private === FALSE || !openssl_pkey_export($private, $private_pem)) {
      throw new \RuntimeException('Could not generate an OAuth test key pair.');
    }
    file_put_contents($path . '/private.key', $private_pem);
    $details = openssl_pkey_get_details($private);
    if ($details === FALSE) {
      throw new \RuntimeException('Could not read the OAuth test key pair.');
    }
    file_put_contents($path . '/public.key', $details['key']);
    chmod($path . '/private.key', 0600);
    chmod($path . '/public.key', 0600);

    $this->config('simple_oauth.settings')
      ->set('private_key', $path . '/private.key')
      ->set('public_key', $path . '/public.key')
      ->save();
  }

}
