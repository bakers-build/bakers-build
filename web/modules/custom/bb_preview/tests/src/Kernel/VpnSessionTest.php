<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_preview\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_inbox\Kernel\InboxWorldTrait;
use Drupal\bb_core\Access\VpnSharing;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_preview\Resource\VpnSessionResource;
use Drupal\Core\Session\AccountInterface;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * A runner learns its workspace's VPN login server; no secret is involved.
 */
#[Group('bb_preview')]
#[RunTestsInSeparateProcesses]
final class VpnSessionTest extends KernelTestBase {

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
    'consumers', 'simple_oauth', 'island', 'ui_patterns', 'bb_core', 'bb_api_key', 'bb_inbox', 'bb_addon', 'bb_preview',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('consumer');
    $this->installEntitySchema('oauth2_token');
    $this->buildInboxWorld();
  }

  /**
   * Without a login server the answer is NULL.
   */
  public function testNoLoginServer(): void {
    self::assertNull($this->loginServer($this->conductorOwner));
  }

  /**
   * The answer is the login server of the conductor's workspace.
   */
  public function testWorkspaceLoginServer(): void {
    $this->fixture('a', 'bb_workspace')->set('vpn_login_server', 'https://vpn.example.org')->save();
    self::assertSame('https://vpn.example.org', $this->loginServer($this->conductorOwner));
  }

  /**
   * A runner of an attached workspace gets the address of the network's owner.
   */
  public function testAttachedWorkspaceLoginServer(): void {
    $owner = $this->fixture('b', 'bb_workspace');
    $attached = $this->fixture('a', 'bb_workspace');
    self::assertInstanceOf(BbWorkspaceInterface::class, $owner);
    self::assertInstanceOf(BbWorkspaceInterface::class, $attached);
    $owner->set('vpn_login_server', 'https://vpn.example.org')->set('vpn_sync_account', $this->worldOwner->id())->save();
    $attached->set('slug', 'side-a')->save();
    $sharing = $this->container->get(VpnSharing::class);

    $sharing->attach($attached, $sharing->invite($owner, $attached->getSlug()));
    self::assertSame('https://vpn.example.org', $this->loginServer($this->conductorOwner));

    $sharing->detach($attached);
    self::assertNull($this->loginServer($this->conductorOwner));
  }

  /**
   * The runner learns its machine's UUID, which its network tag carries.
   */
  public function testMachineUuid(): void {
    self::assertNull($this->session($this->conductorOwner)->getField('machine_uuid'));
    $machine = $this->createEntity('bb_machine', [
      'name' => 'box',
      'host_key' => 'box',
      'owner_user_id' => $this->conductorOwner->id(),
    ]);
    $this->conductor->set('machine', $machine->id())->save();
    self::assertSame($machine->uuid(), $this->session($this->conductorOwner)->getField('machine_uuid'));
  }

  /**
   * A person's machine may join with the opt-in, a service account's always.
   */
  public function testMayJoin(): void {
    self::assertTrue($this->session($this->conductorOwner)->getField('may_join'), 'no machine yet');
    $machine = $this->createEntity('bb_machine', [
      'name' => 'box',
      'host_key' => 'box',
      'owner_user_id' => $this->conductorOwner->id(),
    ]);
    $this->conductor->set('machine', $machine->id())->save();
    self::assertFalse($this->session($this->conductorOwner)->getField('may_join'));

    $machine->set('vpn_opt_in', TRUE)->save();
    self::assertTrue($this->session($this->conductorOwner)->getField('may_join'));

    $bot = User::create([
      'name' => 'bot',
      'status' => 1,
      'bb_service_workspace' => $this->fixture('a', 'bb_workspace')->id(),
    ]);
    $bot->save();
    $machine->set('vpn_opt_in', FALSE)->set('owner_user_id', $bot->id())->save();
    self::assertTrue($this->session($this->conductorOwner)->getField('may_join'), 'service account');
  }

  /**
   * The runner learns its machine's SSH user, bakers by default.
   */
  public function testSshUser(): void {
    self::assertSame('bakers', $this->session($this->conductorOwner)->getField('ssh_user'), 'no machine yet');
    $machine = $this->createEntity('bb_machine', [
      'name' => 'box',
      'host_key' => 'box',
      'owner_user_id' => $this->conductorOwner->id(),
    ]);
    $this->conductor->set('machine', $machine->id())->save();
    self::assertSame('bakers', $this->session($this->conductorOwner)->getField('ssh_user'));

    $machine->set('ssh_user', 'cw')->save();
    self::assertSame('cw', $this->session($this->conductorOwner)->getField('ssh_user'));
  }

  /**
   * The runner learns its machine's host name; no valid name gives NULL.
   */
  public function testHost(): void {
    $machine = $this->createEntity('bb_machine', [
      'name' => 'box',
      'host_key' => 'Box-1',
      'owner_user_id' => $this->conductorOwner->id(),
    ]);
    $this->conductor->set('machine', $machine->id())->save();
    self::assertSame('bb-box-1', $this->session($this->conductorOwner)->getField('host'));

    $machine->set('host_key', 'my box')->save();
    self::assertNull($this->session($this->conductorOwner)->getField('host'));
  }

  /**
   * Another user's conductor is refused.
   */
  public function testOtherUsersConductor403(): void {
    $this->expectException(AccessDeniedHttpException::class);
    $this->loginServer($this->contributor);
  }

  /**
   * The login server is an https origin: host and optional port, nothing else.
   */
  #[DataProvider('loginServers')]
  public function testLoginServerValidation(string $value, bool $valid): void {
    $workspace = $this->fixture('a', 'bb_workspace')->set('vpn_login_server', $value);
    self::assertSame($valid, $workspace->get('vpn_login_server')->validate()->count() === 0, $value);
  }

  /**
   * Login server values and whether each is valid.
   *
   * @return array<string, array{string, bool}>
   *   The cases.
   */
  public static function loginServers(): array {
    return [
      'host' => ['https://vpn.example.org', TRUE],
      'host and port' => ['https://vpn.example.org:8443', TRUE],
      'http' => ['http://vpn.example.org', FALSE],
      'path' => ['https://vpn.example.org/x', FALSE],
      'trailing slash' => ['https://vpn.example.org/', FALSE],
      'user info' => ['https://u@vpn.example.org', FALSE],
      'query' => ['https://vpn.example.org?a=1', FALSE],
      'no scheme' => ['vpn.example.org', FALSE],
      'trailing newline' => ["https://vpn.example.org\n", FALSE],
    ];
  }

  /**
   * The login server the given account is told.
   */
  private function loginServer(AccountInterface $account): ?string {
    return $this->session($account)->getField('login_server');
  }

  /**
   * Asks for the VPN session as the given account.
   */
  private function session(AccountInterface $account): ResourceObject {
    // Each request loads the conductor and its machine anew.
    $this->container->get('entity_type.manager')->getStorage('bb_conductor')->resetCache();
    $this->container->get('current_user')->setAccount($account);
    $resource = VpnSessionResource::create($this->container);
    $resource->setResourceResponseFactory($this->container->get('jsonapi_resources.resource_response_factory'));
    $resource->setDocumentExtractor($this->container->get('jsonapi_resources.document_extractor'));
    $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/vnd.api+json'], (string) json_encode(['data' => ['attributes' => ['conductor_id' => $this->conductor->getConductorId()]]]));
    $response = $resource->process($request);
    self::assertSame(200, $response->getStatusCode());
    $object = $response->getResponseData()->getData()->getIterator()->current();
    self::assertInstanceOf(ResourceObject::class, $object);
    return $object;
  }

}
