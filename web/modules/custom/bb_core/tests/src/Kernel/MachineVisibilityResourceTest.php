<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The private-network sync reads machine visibility, and nobody else does.
 *
 * Per machine its machine_id and the e-mails of its active viewers, plus the
 * e-mails of blocked accounts; only a service account holding the shipped
 * `bb_vpn_sync` role reads it, and only over OAuth.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class MachineVisibilityResourceTest extends KernelTestBase {

  use OgScopeFixtureTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'serialization', 'options', 'image', 'file',
    'text', 'link', 'filter', 'field', 'state_machine', 'entity', 'og',
    'consumers', 'simple_oauth', 'views', 'path_alias', 'bb_core', 'bb_api_key',
    'jsonapi', 'jsonapi_resources',
  ];

  /**
   * Fixture accounts by name.
   *
   * @var array<string, \Drupal\user\UserInterface>
   */
  private array $accounts = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'og_membership', 'bb_workspace', 'bb_group', 'bb_team', 'bb_project', 'bb_machine', 'consumer'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user', 'jsonapi']);
    $this->installOgScopeFixture();
    $this->installConfig(['bb_api_key']);
    $role = Yaml::decode((string) file_get_contents(DRUPAL_ROOT . '/../config/sync/user.role.bb_vpn_sync.yml'));
    Role::create($role)->save();
    // Uid 1 bypasses every check, so it stays out of the fixture accounts.
    User::create(['name' => 'root', 'status' => 1])->save();

    $workspace = $this->create('bb_workspace', ['name' => 'Acme', 'slug' => 'acme']);
    $team = $this->create('bb_team', ['name' => 'Core', 'workspace_id' => $workspace->id()]);
    $bot = $this->account('bot', $workspace);
    $this->addMembership($workspace, $bot, ['contributor']);
    $this->addMembership($team, $bot);
    foreach (['dev', 'gone'] as $name) {
      $this->addMembership($workspace, $this->account($name), ['contributor']);
      $this->addMembership($team, $this->accounts[$name]);
    }
    $this->accounts['gone']->block()->save();
    $this->account('owner');
    $this->account('vpn', $workspace, ['bb_vpn_sync']);
    $this->account('human_with_role', NULL, ['bb_vpn_sync']);

    $this->create('bb_machine', ['name' => 'Bot box', 'host_key' => 'bot-box', 'owner_user_id' => $bot->id()]);
    $this->create('bb_machine', ['name' => 'Own box', 'host_key' => 'own-box', 'owner_user_id' => $this->accounts['owner']->id()]);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * The sync bot reads every machine's active viewers and the blocked accounts.
   */
  public function testTheSyncBotReadsViewersAndBlockedAccounts(): void {
    $response = $this->request($this->accounts['vpn']);
    self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $body = json_decode((string) $response->getContent(), TRUE);
    self::assertSame([
      'machines' => [
        ['machine_id' => 'bot-box', 'viewers' => ['bot@example.com', 'dev@example.com']],
        ['machine_id' => 'own-box', 'viewers' => ['owner@example.com']],
      ],
      'blocked' => ['gone@example.com'],
    ], $body['data'][0]['attributes']);
  }

  /**
   * Anonymous, a human holding the role and a bot without it are denied.
   */
  public function testEveryoneElseIsDenied(): void {
    $denied = [
      'anonymous' => new AnonymousUserSession(),
      'human_with_role' => $this->accounts['human_with_role'],
      'bot_without_role' => $this->accounts['bot'],
    ];
    foreach ($denied as $name => $account) {
      self::assertSame(403, $this->request($account)->getStatusCode(), $name);
    }
  }

  /**
   * The route takes only OAuth bearer tokens, never a cookie session.
   */
  public function testTheRouteAcceptsOnlyOauth(): void {
    $route = $this->container->get('router.route_provider')->getRouteByName('bb_core.machine_visibility');
    self::assertSame(['oauth2'], $route->getOption('_auth'));
  }

  /**
   * Requests the resource as one account.
   */
  private function request(AccountInterface $account): Response {
    $this->container->get('current_user')->setAccount($account);
    $request = Request::create('/jsonapi/bakers/machine-visibility');
    $request->headers->set('Accept', 'application/vnd.api+json');
    return $this->container->get('http_kernel')->handle($request, HttpKernelInterface::SUB_REQUEST);
  }

  /**
   * Creates an active account; a workspace makes it a service account.
   *
   * @param string $name
   *   The account name, also its e-mail's local part.
   * @param \Drupal\Core\Entity\ContentEntityInterface|null $workspace
   *   The service account's workspace, or NULL for a human.
   * @param list<string> $roles
   *   Site roles.
   */
  private function account(string $name, ?ContentEntityInterface $workspace = NULL, array $roles = []): UserInterface {
    $user = User::create([
      'name' => $name,
      'mail' => $name . '@example.com',
      'status' => 1,
      'roles' => $roles,
      'bb_service_workspace' => $workspace?->id(),
    ]);
    $user->save();
    return $this->accounts[$name] = $user;
  }

  /**
   * Creates and saves an entity of the given type.
   *
   * @param string $entity_type_id
   *   The entity type id.
   * @param array<string, mixed> $values
   *   The field values.
   */
  private function create(string $entity_type_id, array $values): ContentEntityInterface {
    $entity = $this->container->get('entity_type.manager')->getStorage($entity_type_id)->create($values);
    self::assertInstanceOf(ContentEntityInterface::class, $entity);
    $entity->save();
    return $entity;
  }

}
