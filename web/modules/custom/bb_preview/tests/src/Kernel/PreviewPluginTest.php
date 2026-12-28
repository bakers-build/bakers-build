<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_preview\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_inbox\Kernel\InboxWorldTrait;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_preview\Controller\PreviewPluginController;
use Drupal\bb_preview\PreviewNames;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The frps server plugin: who may log in and which proxies frps may open.
 */
#[Group('bb_preview')]
#[RunTestsInSeparateProcesses]
final class PreviewPluginTest extends KernelTestBase {

  use InboxWorldTrait;

  private const SECRET = 'plugin-secret';

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'field', 'filter', 'og', 'file', 'image',
    'serialization', 'jsonapi', 'jsonapi_resources',
    'island', 'ui_patterns', 'bb_core', 'bb_inbox', 'bb_addon', 'bb_preview',
  ];

  /**
   * The world conductor's token.
   */
  private string $token;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->buildInboxWorld();
    $this->setSetting('bakers_preview', [
      'domain' => 'preview.test',
      'secret' => self::SECRET,
      'route_limit' => 3,
      'bandwidth' => '2MB',
    ]);
    $this->token = $this->names()->issueToken($this->conductor);
  }

  /**
   * Login refuses unknown, revoked and inactive tokens and admits a valid one.
   */
  public function testLoginAdmitsOnlyAnActiveConductorsCurrentToken(): void {
    self::assertSame(['reject' => FALSE, 'unchange' => TRUE], $this->login($this->token));
    self::assertTrue($this->login('unknown')['reject']);
    self::assertTrue($this->login('')['reject']);

    $old = $this->token;
    $this->token = $this->names()->issueToken($this->reloadConductor());
    self::assertTrue($this->login($old)['reject'], 'A replaced token is refused.');
    self::assertFalse($this->login($this->token)['reject']);

    $this->names()->revokeToken($this->reloadConductor());
    self::assertTrue($this->login($this->token)['reject'], 'A revoked token is refused.');

    $this->token = $this->names()->issueToken($this->reloadConductor());
    $this->reloadConductor()->set('active', FALSE)->save();
    self::assertTrue($this->login($this->token)['reject'], 'Deactivating clears the token.');
    self::assertNull($this->reloadConductor()->get('preview_token')->value);
  }

  /**
   * Only an http proxy on the one assigned name of the conductor's ticket.
   */
  public function testNewProxyRefusesEverythingButTheAssignedHttpName(): void {
    $own = $this->label($this->conductor, $this->ticket, 'web');
    foreach (['tcp', 'udp', 'https', 'stcp', 'xtcp', 'sudp', 'tcpmux'] as $type) {
      self::assertTrue($this->newProxy(['proxy_type' => $type, 'subdomain' => $own])['reject'], $type);
    }
    self::assertTrue($this->newProxy(['subdomain' => 'my-free-name'])['reject'], 'free name');
    $forged = substr($own, 0, -1) . (str_ends_with($own, 'a') ? 'b' : 'a');
    self::assertTrue($this->newProxy(['subdomain' => $forged])['reject'], 'forged hash');
    self::assertTrue($this->newProxy([])['reject'], 'no name');
    $two = ['subdomain' => $own, 'custom_domains' => ["$own.preview.test"]];
    self::assertTrue($this->newProxy($two)['reject'], 'two names');
    self::assertTrue($this->newProxy(['custom_domains' => ["$own.elsewhere.test"]])['reject'], 'outside the zone');

    $other = $this->createConductor('node-other', $this->conductorOwner);
    $foreign = $this->label($other, $this->ticket, 'web');
    self::assertTrue($this->newProxy(['subdomain' => $foreign])['reject'], "another conductor's name");
    $this->names()->issueToken($other);

    self::assertTrue($this->newProxy(['subdomain' => $own], 'unknown')['reject'], 'unknown token');
  }

  /**
   * The assigned name opens, with the server's bandwidth limit.
   */
  public function testNewProxyAllowsTheAssignedNameWithBandwidthLimit(): void {
    $own = $this->label($this->conductor, $this->ticket, 'web');
    foreach ([['subdomain' => $own], ['custom_domains' => ["$own.preview.test"]]] as $name) {
      $answer = $this->newProxy($name);
      self::assertFalse($answer['reject']);
      self::assertFalse($answer['unchange']);
      self::assertSame('2MB', $answer['content']['bandwidth_limit']);
      self::assertSame('server', $answer['content']['bandwidth_limit_mode']);
      self::assertSame('http', $answer['content']['proxy_type']);
    }
  }

  /**
   * The route limit counts hosts; CloseProxy and a new login free them.
   */
  public function testRouteLimit(): void {
    $label = fn (string $key): string => $this->label($this->conductor, $this->ticket, $key);
    $names = array_map($label, ['a', 'b', 'c', 'd']);
    foreach (array_slice($names, 0, 3) as $index => $name) {
      self::assertFalse($this->newProxy(['subdomain' => $name], proxy: "p$index")['reject']);
    }
    self::assertFalse($this->newProxy(['subdomain' => $names[0]], proxy: 'p0')['reject'], 'The same host again is counted once.');
    self::assertTrue($this->newProxy(['subdomain' => $names[3]], proxy: 'p3')['reject'], 'Over the limit.');

    $this->call('CloseProxy', ['user' => $this->user($this->token), 'proxy_name' => 'p1']);
    self::assertFalse($this->newProxy(['subdomain' => $names[3]], proxy: 'p3')['reject'], 'CloseProxy frees one.');
    self::assertTrue($this->newProxy(['subdomain' => $names[1]], proxy: 'p1')['reject']);

    $this->login($this->token);
    self::assertFalse($this->newProxy(['subdomain' => $names[1]], proxy: 'p1')['reject'], 'A new login resets the routes.');
  }

  /**
   * A wrong secret or a server without a preview domain answers 404.
   */
  public function testWrongSecretOrNoDomainIsNotFound(): void {
    foreach (['wrong', ''] as $secret) {
      try {
        $this->controller()->handle($secret, $this->request('Login', ['metas' => ['token' => $this->token]]));
        self::fail("Secret '$secret' was accepted.");
      }
      catch (NotFoundHttpException) {
      }
    }
    $this->setSetting('bakers_preview', []);
    $this->expectException(NotFoundHttpException::class);
    $this->controller()->handle(self::SECRET, $this->request('Login', ['metas' => ['token' => $this->token]]));
  }

  /**
   * Logs in with a token.
   *
   * @return array<string, mixed>
   *   The plugin's answer.
   */
  private function login(string $token): array {
    return $this->call('Login', ['metas' => ['token' => $token]]);
  }

  /**
   * Asks for a proxy; http unless the content says otherwise.
   *
   * @param array<string, mixed> $content
   *   The proxy content.
   * @param string|null $token
   *   The token; defaults to the conductor's.
   * @param string $proxy
   *   The proxy name.
   *
   * @return array<string, mixed>
   *   The plugin's answer.
   */
  private function newProxy(array $content, ?string $token = NULL, string $proxy = 'web'): array {
    return $this->call('NewProxy', $content + [
      'user' => $this->user($token ?? $this->token),
      'proxy_name' => $proxy,
      'proxy_type' => 'http',
    ]);
  }

  /**
   * The user block frps sends with proxy operations.
   *
   * @return array<string, mixed>
   *   The user block.
   */
  private function user(string $token): array {
    return ['user' => '', 'metas' => ['token' => $token], 'run_id' => 'run-1'];
  }

  /**
   * Sends one operation with the right secret.
   *
   * @param string $op
   *   The operation.
   * @param array<string, mixed> $content
   *   The content.
   *
   * @return array<string, mixed>
   *   The decoded answer.
   */
  private function call(string $op, array $content): array {
    $response = $this->controller()->handle(self::SECRET, $this->request($op, $content));
    self::assertSame(200, $response->getStatusCode());
    return json_decode((string) $response->getContent(), TRUE, flags: JSON_THROW_ON_ERROR);
  }

  /**
   * The request frps sends.
   *
   * @param string $op
   *   The operation.
   * @param array<string, mixed> $content
   *   The content.
   */
  private function request(string $op, array $content): Request {
    $body = json_encode(['version' => '0.1.0', 'op' => $op, 'content' => $content], JSON_THROW_ON_ERROR);
    return Request::create("/_preview/frps/x?op=$op&version=0.1.0", 'POST', content: $body);
  }

  /**
   * The assigned label.
   */
  private function label(BbConductorInterface $conductor, BbTicketInterface $ticket, string $key): string {
    return $this->names()->assigned($conductor, $ticket, $key);
  }

  /**
   * The names service.
   */
  private function names(): PreviewNames {
    return $this->container->get(PreviewNames::class);
  }

  /**
   * The controller.
   */
  private function controller(): PreviewPluginController {
    return PreviewPluginController::create($this->container);
  }

  /**
   * The world conductor, fresh from storage.
   */
  private function reloadConductor(): BbConductorInterface {
    $conductor = $this->container->get('entity_type.manager')->getStorage('bb_conductor')->loadUnchanged($this->conductor->id());
    self::assertInstanceOf(BbConductorInterface::class, $conductor);
    return $conductor;
  }

}
