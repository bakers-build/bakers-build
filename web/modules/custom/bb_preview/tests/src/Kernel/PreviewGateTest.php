<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_preview\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_addon\Kernel\AddonFixtureTrait;
use Drupal\Tests\bb_inbox\Kernel\InboxWorldTrait;
use Drupal\bb_addon\Controller\LinkEntryController;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_inbox\Entity\BbInboxMessageInterface;
use Drupal\bb_preview\Controller\PreviewGateController;
use Drupal\bb_preview\GateToken;
use Drupal\bb_preview\PreviewHosts;
use Drupal\bb_preview\PreviewNames;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The preview gate: entry token, host cookie, clean URL and the way back in.
 */
#[Group('bb_preview')]
#[RunTestsInSeparateProcesses]
final class PreviewGateTest extends KernelTestBase {

  use AddonFixtureTrait;
  use InboxWorldTrait;

  private const APP = 'https://app.test';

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
   * The assigned preview host of the world ticket.
   */
  private string $host;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->buildInboxWorld();
    $this->installEntitySchema('bb_addon');
    $this->fixture('a', 'bb_workspace')->set('slug', 'side-a')->save();
    $this->container->get('router.builder')->rebuild();
    $this->setSetting('bakers_preview', ['domain' => 'preview.test', 'secret' => 's', 'app_url' => self::APP]);
    $this->storeAddon([
      'name' => 'links',
      'version' => '1.0.0',
      'contract' => 2,
      'label' => 'Links',
      'messages' => [
        'web' => ['label' => 'Open the preview', 'access' => 'update'],
        'login' => ['label' => 'Log in', 'access' => 'update'],
      ],
    ], [$this->conductor]);
    $names = $this->container->get(PreviewNames::class);
    $this->host = $names->assigned($this->conductor, $this->ticket, 'web') . '.preview.test';
    // The runner is logged in to frps and shares the host.
    $names->issueToken($this->conductor);
    $this->container->get(PreviewHosts::class)->open($this->host, (string) $this->conductor->uuid(), 'run', 'web');
  }

  /**
   * A revoked runner, or a host it no longer shares, is down at once.
   */
  public function testPreviewWithoutLiveRunnerIsDown(): void {
    $cookie = 'bakers_preview=' . $this->mint(28800, GateToken::COOKIE);
    $entry = '/.bakers/gate?t=' . $this->mint(120) . '&to=/';
    self::assertSame(200, $this->gate('/', $cookie)->getStatusCode());

    $this->container->get(PreviewNames::class)->revokeToken($this->conductor);
    self::assertSame(403, $this->gate('/', $cookie)->getStatusCode(), 'Revoked: the cookie no longer passes.');
    self::assertSame(403, $this->gate($entry)->getStatusCode(), 'Revoked: no new cookie.');
    self::assertSame(403, $this->gate('/')->getStatusCode(), 'Revoked: no way back in.');

    $this->container->get(PreviewNames::class)->issueToken($this->conductor);
    self::assertSame(200, $this->gate('/', $cookie)->getStatusCode());
    $this->container->get(PreviewHosts::class)->close((string) $this->conductor->uuid(), 'run', 'web');
    self::assertSame(403, $this->gate('/', $cookie)->getStatusCode(), 'Closed: the host is not shared.');
  }

  /**
   * A runner cannot send its ticket's visitors to another ticket's preview.
   */
  public function testFollowLeavesForeignPreviewHostsAlone(): void {
    $foreign = $this->container->get(PreviewNames::class)->label('OTHER-1', (string) $this->conductor->uuid(), 'f0f0f0f0-0000-4000-8000-000000000000', 'web') . '.preview.test';
    $location = $this->follow($this->answered("https://$foreign/x"))->headers->get('Location');
    self::assertSame("https://$foreign/x", $location, 'No entry token for a host this link was not assigned.');
    self::assertNull($this->container->get(PreviewHosts::class)->entry($foreign), 'The foreign host keeps its own entry point.');
  }

  /**
   * A link answering on another assigned host of its ticket is gated too.
   *
   * The ports add-on names the tunnel after the service (`web`), not the link.
   */
  public function testFollowGatesAnyHostAssignedToTheTicket(): void {
    $location = (string) $this->follow($this->answered("https://$this->host/x", NULL, 'login'), 'login')->headers->get('Location');
    self::assertStringStartsWith("https://$this->host/.bakers/gate?", $location);
    self::assertSame('login', $this->container->get(PreviewHosts::class)->entry($this->host)['key'] ?? NULL, 'The entry goes back through the login link.');
    self::assertStringEndsWith('/link/login', (string) $this->enter($this->host, '/')->headers->get('Location'));
  }

  /**
   * A well-formed preview name never assigned to anything is not gated.
   */
  public function testFollowLeavesUnassignedPreviewHostsAlone(): void {
    $unassigned = strtolower($this->ticket->getIdentifier()) . '-web-aaaaaaaa.preview.test';
    $location = $this->follow($this->answered("https://$unassigned/x"))->headers->get('Location');
    self::assertSame("https://$unassigned/x", $location);
    self::assertNull($this->container->get(PreviewHosts::class)->entry($unassigned));
  }

  /**
   * The entry token sets a host-only, HttpOnly, Lax cookie and goes to `to`.
   */
  public function testEntryTokenSetsTheHostCookie(): void {
    $response = $this->gate('/.bakers/gate?t=' . $this->mint(120) . '&to=' . rawurlencode('/dash?x=1'));
    self::assertSame(401, $response->getStatusCode());
    self::assertSame('/dash?x=1', $response->headers->get('X-Gate-Location'));
    $cookie = strtolower((string) $response->headers->get('X-Gate-Set-Cookie'));
    self::assertStringStartsWith('bakers_preview=', $cookie);
    self::assertStringContainsString('; path=/', $cookie);
    self::assertStringContainsString('; httponly', $cookie);
    self::assertStringContainsString('; samesite=lax', $cookie);
    self::assertStringNotContainsString('domain=', $cookie);
    self::assertStringNotContainsString('secure', $cookie, 'Not on plain http.');
    $value = explode(';', substr((string) $response->headers->get('X-Gate-Set-Cookie'), strlen('bakers_preview=')))[0];
    self::assertSame((int) $this->contributor->id(), $this->container->get(GateToken::class)->verify(urldecode($value), $this->host, GateToken::COOKIE));

    $secure = $this->gate('/.bakers/gate?t=' . $this->mint(120) . '&to=/', https: TRUE);
    self::assertStringContainsString('; secure', strtolower((string) $secure->headers->get('X-Gate-Set-Cookie')));
  }

  /**
   * The `to` path never leaves the host.
   */
  public function testToStaysOnTheHost(): void {
    foreach (['//evil.test/x', 'https://evil.test/', '/\\evil.test', 'relative', "/a\r\nSet-Cookie: x=1", ''] as $to) {
      $response = $this->gate('/.bakers/gate?t=' . $this->mint(120) . '&to=' . rawurlencode($to));
      self::assertSame('/', $response->headers->get('X-Gate-Location'), "to=$to");
    }
  }

  /**
   * A token of another host, an expired one or a cookie goes to the entry.
   */
  public function testRefusedTokenGoesToTheEntryPoint(): void {
    $other = $this->container->get(GateToken::class)->mint('x-1-web-abcdefgh.preview.test', (int) $this->contributor->id(), 120, GateToken::ENTRY);
    foreach ([$other, $this->mint(-1), 'garbage', $this->mint(28800, GateToken::COOKIE)] as $token) {
      $response = $this->gate('/.bakers/gate?t=' . $token . '&to=/deep');
      self::assertSame(401, $response->getStatusCode());
      self::assertSame(self::APP . '/_preview/enter/' . $this->host . '?to=' . rawurlencode('/deep'), $response->headers->get('X-Gate-Location'));
      self::assertFalse($response->headers->has('X-Gate-Set-Cookie'));
    }
  }

  /**
   * A valid cookie passes, and the app never sees it.
   */
  public function testValidCookiePassesWithoutTheGateCookie(): void {
    $cookie = $this->mint(28800, GateToken::COOKIE);
    $response = $this->gate('/page', "a=1; bakers_preview=$cookie; b=2");
    self::assertSame(200, $response->getStatusCode());
    self::assertSame('a=1; b=2', $response->headers->get('X-Gate-Cookie'));
    self::assertSame('', $this->gate('/page', "bakers_preview=$cookie")->headers->get('X-Gate-Cookie'));
  }

  /**
   * Without a valid cookie the request goes to the entry point with its path.
   */
  public function testMissingOrExpiredCookieGoesToTheEntryPoint(): void {
    $cookies = [
      '',
      'bakers_preview=' . $this->mint(-1, GateToken::COOKIE),
      'bakers_preview=x',
      'bakers_preview=' . $this->mint(120),
    ];
    foreach ($cookies as $cookie) {
      $response = $this->gate('/path?q=1', $cookie);
      self::assertSame(401, $response->getStatusCode());
      self::assertSame(self::APP . '/_preview/enter/' . $this->host . '?to=' . rawurlencode('/path?q=1'), $response->headers->get('X-Gate-Location'));
    }
  }

  /**
   * A host outside the zone is refused.
   */
  public function testHostOutsideTheZoneIsForbidden(): void {
    foreach (['app.test', 'a.b.preview.test', 'preview.test', 'x.preview.test.evil'] as $host) {
      self::assertSame(403, $this->gate('/', '', host: $host)->getStatusCode(), $host);
    }
  }

  /**
   * A preview answer goes through the gate with a fresh, host-bound token.
   */
  public function testFollowSendsPreviewAnswersThroughTheGate(): void {
    $message = $this->answered("http://$this->host:8081/some/path?q=1", ['user' => 'u', 'password' => 'p']);
    $location = (string) $this->follow($message)->headers->get('Location');
    self::assertStringStartsWith("http://$this->host:8081/.bakers/gate?", $location);
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    self::assertSame('/some/path?q=1', $query['to']);
    self::assertIsString($query['t']);
    self::assertSame((int) $this->contributor->id(), $this->container->get(GateToken::class)->verify($query['t'], $this->host, GateToken::ENTRY));
    self::assertStringNotContainsString('@', $location, 'No credentials in the URL.');
  }

  /**
   * The entry point keeps the original path across a fresh runner answer.
   */
  public function testEnterReturnsToTheOriginalPath(): void {
    $this->follow($this->answered("https://$this->host/"));
    $response = $this->enter($this->host, '/deep?x=1');
    self::assertSame(302, $response->getStatusCode());
    self::assertStringEndsWith('/link/web', (string) $response->headers->get('Location'));

    $location = (string) $this->follow($this->answered("https://$this->host/"))->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    self::assertSame('/deep?x=1', $query['to']);
  }

  /**
   * A runner that logs in again keeps its visitors' way back in.
   */
  public function testEntryOutlivesRunnerRelogin(): void {
    $this->follow($this->answered("https://$this->host/"));
    $hosts = $this->container->get(PreviewHosts::class);
    $hosts->reset((string) $this->conductor->uuid());
    self::assertNull($hosts->conductorOf($this->host), 'The login frees the route.');
    $hosts->open($this->host, (string) $this->conductor->uuid(), 'run2', 'web');
    self::assertStringEndsWith('/link/web', (string) $this->enter($this->host, '/')->headers->get('Location'));
  }

  /**
   * An unknown host has no entry point.
   */
  public function testEnterUnknownHostIsNotFound(): void {
    $this->expectException(NotFoundHttpException::class);
    $this->enter($this->host, '/');
  }

  /**
   * A non-preview answer is followed unchanged.
   */
  public function testOtherAnswersAreUnchanged(): void {
    $location = $this->follow($this->answered('https://elsewhere.test/a?b=1'))->headers->get('Location');
    self::assertSame('https://elsewhere.test/a?b=1', $location);
  }

  /**
   * Asks the gate, as nginx's auth_request does.
   */
  private function gate(string $uri, string $cookie = '', bool $https = FALSE, ?string $host = NULL): Response {
    $request = Request::create(($https ? 'https' : 'http') . '://' . ($host ?? $this->host) . '/_preview/gate');
    $request->headers->set('X-Original-URI', $uri);
    if ($cookie !== '') {
      $request->headers->set('Cookie', $cookie);
      foreach (explode('; ', $cookie) as $pair) {
        [$name, $value] = explode('=', $pair, 2);
        $request->cookies->set($name, $value);
      }
    }
    return PreviewGateController::create($this->container)->gate($request);
  }

  /**
   * Opens the entry point for a host as the contributor.
   */
  private function enter(string $host, string $to): Response {
    $this->container->get('current_user')->setAccount($this->contributor);
    return PreviewGateController::create($this->container)->enter($host, Request::create('/', 'GET', ['to' => $to]));
  }

  /**
   * A token for the contributor on the world host.
   */
  private function mint(int $ttl, string $purpose = GateToken::ENTRY): string {
    return $this->container->get(GateToken::class)->mint($this->host, (int) $this->contributor->id(), $ttl, $purpose);
  }

  /**
   * A done `links.<key>` message with the given link.
   *
   * @param string $url
   *   The link.
   * @param array<string, string>|null $access
   *   Access credentials of the answer, if any.
   * @param string $key
   *   The link key.
   */
  private function answered(string $url, ?array $access = NULL, string $key = 'web'): BbInboxMessageInterface {
    $message = $this->send($this->contributor, "links.$key");
    self::assertSame([], $this->writeResult($message, 'done', ['markdown' => "[Open](<$url>)"] + ($access === NULL ? [] : ['access' => $access])));
    return $message;
  }

  /**
   * Follows the message as the contributor.
   */
  private function follow(BbInboxMessageInterface $message, string $key = 'web'): Response {
    $this->container->get('current_user')->setAccount($this->contributor);
    $ticket = $this->container->get('entity_type.manager')->getStorage('bb_ticket')->loadUnchanged($this->ticket->id());
    self::assertInstanceOf(BbTicketInterface::class, $ticket);
    return LinkEntryController::create($this->container)->follow($ticket, $key, $this->reloadMessage($message));
  }

}
