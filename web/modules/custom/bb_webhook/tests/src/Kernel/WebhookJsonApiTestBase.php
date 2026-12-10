<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_webhook\Kernel;

use Drupal\bb_webhook\Entity\BbWebhookInterface;
use Drupal\consumers\Entity\Consumer;
use Drupal\Core\Config\FileStorage;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\simple_oauth\Authentication\TokenAuthUser;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Entity\Oauth2TokenInterface;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Webhooks over JSON:API, as an account or with a real access token.
 */
abstract class WebhookJsonApiTestBase extends WebhookKernelTestBase {

  protected const PATH = '/jsonapi/bb_webhook/bb_webhook';

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image', 'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'filter', 'field', 'og', 'views', 'serialization',
    'path_alias', 'consumers', 'simple_oauth', 'jsonapi', 'bb_core',
    'bb_api_key', 'bb_activity', 'bb_webhook',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('oauth2_token');
    $this->installConfig(['consumers', 'simple_oauth', 'jsonapi']);
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * A POST document for a webhook of the side's group.
   *
   * @return array<string, mixed>
   *   The JSON:API document.
   */
  protected function createDocument(string $side, string $name, ?string $secret = NULL): array {
    $attributes = ['name' => $name, 'url' => "https://hooks.example.com/$name", 'enabled' => TRUE];
    if ($secret !== NULL) {
      $attributes['secret'] = $secret;
    }
    return [
      'data' => [
        'type' => 'bb_webhook--bb_webhook',
        'attributes' => $attributes,
        'relationships' => [
          'workspace_id' => [
            'data' => ['type' => 'bb_workspace--bb_workspace', 'id' => $this->fixture($side, 'bb_workspace')->uuid()],
          ],
          'group_id' => [
            'data' => ['type' => 'bb_group--bb_group', 'id' => $this->fixture($side, 'bb_group')->uuid()],
          ],
        ],
      ],
    ];
  }

  /**
   * A PATCH document.
   *
   * @param string $uuid
   *   The webhook UUID.
   * @param array<string, mixed> $attributes
   *   The attributes to change.
   * @param array<string, mixed> $relationships
   *   The relationships to change.
   *
   * @return array<string, mixed>
   *   The JSON:API document.
   */
  protected function patchDocument(string $uuid, array $attributes, array $relationships = []): array {
    $data = ['type' => 'bb_webhook--bb_webhook', 'id' => $uuid];
    if ($attributes !== []) {
      $data['attributes'] = $attributes;
    }
    if ($relationships !== []) {
      $data['relationships'] = $relationships;
    }
    return ['data' => $data];
  }

  /**
   * The stored webhook, bypassing the static cache.
   */
  protected function reload(string $uuid): BbWebhookInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_webhook');
    $storage->resetCache();
    $webhooks = $storage->loadByProperties(['uuid' => $uuid]);
    $webhook = reset($webhooks);
    self::assertInstanceOf(BbWebhookInterface::class, $webhook);
    return $webhook;
  }

  /**
   * A client_credentials token of uid 1 holding the real bb:session scopes.
   *
   * Uid 1 is made a lead of the given side; production uid 1 holds a rank
   * where it created the workspace.
   */
  protected function uid1Token(string $side): AccountInterface {
    $uid1 = User::load(1);
    self::assertNotNull($uid1);
    $this->addMembership($this->fixture($side, 'bb_workspace'), $uid1, ['lead']);
    $this->addMembership($this->fixture($side, 'bb_team'), $uid1, []);
    return $this->sessionToken($uid1);
  }

  /**
   * Creates the real bb:session scopes from config/sync, once.
   */
  protected function installSessionScopes(): void {
    $sync = new FileStorage(DRUPAL_ROOT . '/../config/sync');
    $storage = $this->container->get('entity_type.manager')->getStorage('oauth2_scope');
    foreach ($sync->listAll('simple_oauth.oauth2_scope.bb_session') as $name) {
      $data = $sync->read($name);
      self::assertIsArray($data);
      // Only the grant under test; the others' schema needs other modules.
      $data['grant_types'] = array_intersect_key($data['grant_types'], ['client_credentials' => TRUE]);
      if ($storage->load($data['id']) === NULL) {
        $storage->create($data)->save();
      }
    }
  }

  /**
   * A client_credentials token of the user, holding the real bb:session scopes.
   */
  protected function sessionToken(UserInterface $user): AccountInterface {
    $this->installSessionScopes();
    $consumer = Consumer::create([
      'client_id' => 'krew-' . $user->id(),
      'label' => 'krew',
      'confidential' => FALSE,
      'grant_types' => ['client_credentials'],
      'scopes' => ['bb_session'],
      'user_id' => $user->id(),
    ]);
    $consumer->save();
    $token = $this->container->get('entity_type.manager')->getStorage('oauth2_token')->create([
      'bundle' => 'access_token',
      'client' => $consumer->id(),
      'scopes' => ['bb_session'],
      'value' => 'krew-token-' . $user->id(),
      'expire' => time() + 3600,
      'status' => TRUE,
    ]);
    self::assertInstanceOf(Oauth2TokenInterface::class, $token);
    // A client_credentials mint leaves auth_user_id empty.
    $token->set('auth_user_id', NULL);
    $token->save();
    self::assertInstanceOf(Oauth2Scope::class, $this->container->get('entity_type.manager')->getStorage('oauth2_scope')->load('bb_session'));
    return new TokenAuthUser(
      $this->container->get('permission_checker'),
      $token,
      $this->container->get('psr7.http_message_factory'),
      $this->container->get('request_stack'),
    );
  }

  /**
   * Sends one JSON:API request as the account.
   *
   * @param string $method
   *   The HTTP method.
   * @param string $path
   *   The path.
   * @param \Drupal\Core\Session\AccountInterface|string $as
   *   The acting account, or a real access token sent as its bearer.
   * @param array<string, mixed>|null $payload
   *   The JSON:API document to send.
   * @param array<string, mixed> $query
   *   The query parameters.
   *
   * @return array{0: int, 1: array<string, mixed>}
   *   The status code and the decoded document.
   */
  protected function jsonApi(string $method, string $path, AccountInterface|string $as, ?array $payload = NULL, array $query = []): array {
    $body = $payload === NULL ? NULL : json_encode($payload, JSON_THROW_ON_ERROR);
    $request = Request::create($path, $method, $query, [], [], [], $body);
    $request->headers->set('Accept', 'application/vnd.api+json');
    if ($payload !== NULL) {
      $request->headers->set('Content-Type', 'application/vnd.api+json');
    }
    if (is_string($as)) {
      $this->container->get('current_user')->setAccount(new AnonymousUserSession());
      $request->headers->set('Authorization', 'Bearer ' . $as);
    }
    else {
      $this->container->get('current_user')->setAccount($as);
    }
    $response = $this->container->get('http_kernel')->handle($request);
    $this->container->get('request_stack')->pop();
    if (is_string($as)) {
      // Authentication leaves the token's account as current_user.
      $this->container->get('current_user')->setAccount(new AnonymousUserSession());
      // An error response leaves the router on a GET context; a later token
      // mint would then match as 405.
      $this->container->get('router.no_access_checks')->setContext($this->container->get('router.request_context'));
    }
    return [$response->getStatusCode(), json_decode((string) $response->getContent(), TRUE) ?? []];
  }

}
