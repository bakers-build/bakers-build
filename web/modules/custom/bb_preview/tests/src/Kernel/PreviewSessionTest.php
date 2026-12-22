<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_preview\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_inbox\Kernel\InboxWorldTrait;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_preview\PreviewNames;
use Drupal\bb_preview\Resource\PreviewHostResource;
use Drupal\bb_preview\Resource\PreviewSessionResource;
use Drupal\Core\Session\AccountInterface;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\jsonapi_resources\Resource\ResourceBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A runner fetches its preview transport settings, token and host names.
 */
#[Group('bb_preview')]
#[RunTestsInSeparateProcesses]
final class PreviewSessionTest extends KernelTestBase {

  use InboxWorldTrait;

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->buildInboxWorld();
    $this->setSetting('bakers_preview', ['domain' => 'preview.test']);
  }

  /**
   * Issuing returns the token once; only its hash is stored.
   */
  public function testIssueReturnsTokenOnceAndStoresHash(): void {
    $session = $this->session($this->conductorOwner, TRUE);
    self::assertSame('preview.test', $session['zone']);
    self::assertSame('frp.preview.test', $session['server_addr']);
    self::assertSame(443, $session['server_port']);
    self::assertSame('wss', $session['protocol']);
    self::assertIsString($session['token']);
    self::assertSame(hash('sha256', $session['token']), $this->reload()->get('preview_token')->value);
    self::assertSame($this->conductor->id(), $this->names()->conductorForToken($session['token'])?->id());

    $again = $this->session($this->conductorOwner, TRUE)['token'];
    self::assertNotSame($session['token'], $again, 'Issuing again replaces the token.');
    self::assertNull($this->names()->conductorForToken($session['token']));
  }

  /**
   * Without issue the answer has the settings but no token, and keeps the old.
   */
  public function testWithoutIssueNoToken(): void {
    $token = $this->names()->issueToken($this->conductor);
    $session = $this->session($this->conductorOwner, FALSE);
    self::assertNull($session['token']);
    self::assertSame('preview.test', $session['zone']);
    self::assertNotNull($this->names()->conductorForToken($token));
  }

  /**
   * The frps address comes from the settings when set.
   */
  public function testFrpSettingsOverrideDefaults(): void {
    $this->setSetting('bakers_preview', [
      'domain' => 'preview.test',
      'frp_addr' => 'nginx',
      'frp_port' => 8082,
      'frp_protocol' => 'websocket',
    ]);
    $session = $this->session($this->conductorOwner, FALSE);
    self::assertSame('nginx', $session['server_addr']);
    self::assertSame(8082, $session['server_port']);
    self::assertSame('websocket', $session['protocol']);
  }

  /**
   * Another user's conductor is refused.
   */
  public function testOtherUsersConductor403(): void {
    $this->expectException(AccessDeniedHttpException::class);
    $this->session($this->contributor, TRUE);
  }

  /**
   * An inactive conductor gets no token.
   */
  public function testInactiveConductor403(): void {
    $this->conductor->set('active', FALSE)->save();
    $this->expectException(AccessDeniedHttpException::class);
    $this->session($this->conductorOwner, TRUE);
  }

  /**
   * A server without a preview domain answers zone NULL and issues nothing.
   */
  public function testNoDomainZoneNull(): void {
    $this->setSetting('bakers_preview', []);
    $session = $this->session($this->conductorOwner, TRUE);
    self::assertNull($session['zone']);
    self::assertNull($session['token']);
    self::assertNull($this->reload()->get('preview_token')->value);
  }

  /**
   * The host is the name the server assigns, under the zone.
   */
  public function testHostIsAssignedName(): void {
    $expected = $this->names()->assigned($this->conductor, $this->ticket, 'web') . '.preview.test';
    self::assertSame($expected, $this->host($this->conductorOwner, $this->ticket->getIdentifier(), 'web'));
  }

  /**
   * A ticket on another conductor gets no name.
   */
  public function testHostForeignTicket403(): void {
    $other = $this->createConductor('node-other', $this->conductorOwner);
    $this->expectException(AccessDeniedHttpException::class);
    $this->host($this->conductorOwner, $this->ticket->getIdentifier(), 'web', $other);
  }

  /**
   * The identifier matches in any case.
   */
  public function testHostAcceptsLowercaseIdentifier(): void {
    self::assertSame(
      $this->host($this->conductorOwner, $this->ticket->getIdentifier(), 'web'),
      $this->host($this->conductorOwner, strtolower($this->ticket->getIdentifier()), 'web'),
    );
  }

  /**
   * An inactive runner gets no host, and a malformed key is unprocessable.
   */
  public function testHostRefusals(): void {
    $valid = [
      'conductor_id' => $this->conductor->getConductorId(),
      'ticket' => $this->ticket->getIdentifier(),
      'key' => 'web',
    ];
    $malformed = ['key' => 'not a key'] + $valid;
    self::assertSame(422, $this->refusal(PreviewHostResource::class, $malformed));
    $this->conductor->set('active', FALSE)->save();
    self::assertSame(403, $this->refusal(PreviewHostResource::class, $valid));
    // Deactivating also unassigns the ticket, a 403 of its own; the runner is
    // checked before the key, so only its refusal turns this 422 into a 403.
    self::assertSame(403, $this->refusal(PreviewHostResource::class, $malformed));
  }

  /**
   * An unknown, missing or malformed runner id is not found on both endpoints.
   */
  public function testUnknownConductor404(): void {
    foreach ([PreviewSessionResource::class, PreviewHostResource::class] as $class) {
      self::assertSame(404, $this->refusal($class, ['conductor_id' => 'node-unknown']));
      self::assertSame(404, $this->refusal($class, []));
      self::assertSame(404, $this->refusal($class, ['conductor_id' => ['node-inbox']]));
    }
  }

  /**
   * The HTTP status a resource refuses the runner's owner with.
   *
   * @param class-string<\Drupal\bb_preview\Resource\PreviewSessionResource|\Drupal\bb_preview\Resource\PreviewHostResource> $class
   *   The resource class.
   * @param array<string, mixed> $attributes
   *   The request attributes.
   */
  private function refusal(string $class, array $attributes): int {
    $this->container->get('current_user')->setAccount($this->conductorOwner);
    try {
      $this->resource($class)->process($this->jsonRequest($attributes));
    }
    catch (HttpException $e) {
      return $e->getStatusCode();
    }
    self::fail('The request was expected to be refused.');
  }

  /**
   * Asks for the session as the given account.
   *
   * @return array<string, mixed>
   *   The attributes.
   */
  private function session(AccountInterface $account, bool $issue): array {
    $this->container->get('current_user')->setAccount($account);
    $response = $this->resource(PreviewSessionResource::class)->process($this->jsonRequest([
      'conductor_id' => $this->conductor->getConductorId(),
      'issue' => $issue,
    ]));
    return $this->attributes($response, ['zone', 'server_addr', 'server_port', 'protocol', 'token']);
  }

  /**
   * Asks for a host as the given account.
   */
  private function host(AccountInterface $account, string $ticket, string $key, ?BbConductorInterface $conductor = NULL): string {
    $this->container->get('current_user')->setAccount($account);
    $response = $this->resource(PreviewHostResource::class)->process($this->jsonRequest([
      'conductor_id' => ($conductor ?? $this->conductor)->getConductorId(),
      'ticket' => $ticket,
      'key' => $key,
    ]));
    return $this->attributes($response, ['host'])['host'];
  }

  /**
   * The named attributes of a one-object response.
   *
   * @param \Drupal\jsonapi\ResourceResponse $response
   *   The response.
   * @param array<string> $fields
   *   The attribute names.
   *
   * @return array<string, mixed>
   *   The attributes.
   */
  private function attributes($response, array $fields): array {
    self::assertSame(200, $response->getStatusCode());
    $object = $response->getResponseData()->getData()->getIterator()->current();
    self::assertInstanceOf(ResourceObject::class, $object);
    $values = [];
    foreach ($fields as $field) {
      $values[$field] = $object->getField($field);
    }
    return $values;
  }

  /**
   * Builds a JSON:API style request carrying data.attributes.
   *
   * @param array<string, mixed> $attributes
   *   The attributes.
   */
  private function jsonRequest(array $attributes): Request {
    return Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/vnd.api+json'], (string) json_encode(['data' => ['attributes' => $attributes]]));
  }

  /**
   * Instantiates a resource with the setters the router would call.
   *
   * @param class-string<T> $class
   *   The resource class.
   *
   * @return T
   *   The resource.
   *
   * @template T of \Drupal\jsonapi_resources\Resource\ResourceBase&\Drupal\Core\DependencyInjection\ContainerInjectionInterface
   */
  private function resource(string $class): ResourceBase {
    $resource = $class::create($this->container);
    $resource->setResourceResponseFactory($this->container->get('jsonapi_resources.resource_response_factory'));
    $resource->setDocumentExtractor($this->container->get('jsonapi_resources.document_extractor'));
    return $resource;
  }

  /**
   * The conductor, reloaded.
   */
  private function reload(): BbConductorInterface {
    $conductor = $this->container->get('entity_type.manager')->getStorage('bb_conductor')->loadUnchanged($this->conductor->id());
    self::assertInstanceOf(BbConductorInterface::class, $conductor);
    return $conductor;
  }

  /**
   * The names service.
   */
  private function names(): PreviewNames {
    return $this->container->get(PreviewNames::class);
  }

}
