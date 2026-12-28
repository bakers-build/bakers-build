<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runner pages live under `runner`; the former `conductor` paths redirect.
 *
 * Requests go through the real http_kernel, as in WorkspaceRouteAccessTest.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ConductorPathRedirectTest extends KernelTestBase {

  use OgScopeFixtureTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og', 'island', 'views', 'link', 'text', 'filter', 'bb_core',
  ];

  /**
   * The workspace at /bakers.
   */
  private ContentEntityInterface $workspace;

  /**
   * The project the runner belongs to.
   */
  private ContentEntityInterface $project;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_workspace', 'bb_group', 'bb_team',
      'bb_project', 'bb_ticket', 'bb_thread', 'bb_run', 'bb_conductor', 'bb_machine',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user']);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $this->config('system.theme')->set('default', 'bb_theme')->save();
    $this->installOgScopeFixture();
    // User 1 bypasses every access check; consume that uid.
    $this->createAccount('root', []);

    $this->workspace = $this->create('bb_workspace', ['name' => 'bakers.build', 'slug' => 'bakers']);
    $group = $this->create('bb_group', ['name' => 'group', 'workspace_id' => $this->workspace->id()]);
    $team = $this->create('bb_team', ['name' => 'team', 'workspace_id' => $this->workspace->id()]);
    $this->project = $this->create('bb_project', [
      'name' => 'bakers.build',
      'key' => 'BB',
      'group_id' => $group->id(),
      'teams' => [$team->id()],
    ]);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Every former conductor path answers 301 to its runner path, query kept.
   *
   * @param string $old
   *   The former path.
   * @param string $new
   *   The runner path it must redirect to.
   */
  #[DataProvider('formerPaths')]
  public function testFormerPathRedirectsToRunnerPath(string $old, string $new): void {
    $response = $this->request($old . '?a=b&destination=/elsewhere');

    self::assertSame(301, $response->getStatusCode());
    self::assertSame($new . '?a=b&destination=/elsewhere', $this->locationPath($response));
  }

  /**
   * The former paths and their runner counterparts.
   *
   * @return array<string, array{string, string}>
   *   Old and new path per case.
   */
  public static function formerPaths(): array {
    return [
      'canonical' => ['/bakers/conductor/7', '/bakers/runner/7'],
      'action' => ['/bakers/conductor/7/action', '/bakers/runner/7/action'],
      'restart' => ['/bakers/conductor/7/restart', '/bakers/runner/7/restart'],
      'delete' => ['/bakers/conductor/7/delete', '/bakers/runner/7/delete'],
      'settings' => ['/bakers/conductor/7/settings', '/bakers/runner/7/settings'],
      'project list' => ['/bakers/project/bb/conductors', '/bakers/project/bb/runners'],
      'user list' => ['/user/3/conductors', '/user/3/runners'],
    ];
  }

  /**
   * A form post to a former path is not turned into a GET.
   */
  public function testPostToFormerPathIsNotRedirected(): void {
    self::assertSame(404, $this->request('/bakers/conductor/7/action', 'POST')->getStatusCode());
  }

  /**
   * The internal prefix stays unaddressable, also in its former form.
   */
  public function testInternalPrefixIsNotRedirected(): void {
    self::assertSame(404, $this->request('/_workspace/bakers/conductor/7')->getStatusCode());
  }

  /**
   * The runner path serves the owner and keeps denying a plain member.
   */
  public function testRunnerPathKeepsAccess(): void {
    $owner = $this->createAccount('owner', ['delete any bb_conductor']);
    $guest = $this->createAccount('guest', []);
    $this->addMembership($this->workspace, $owner);
    $this->addMembership($this->workspace, $guest);
    $runner = $this->create('bb_conductor', [
      'conductor_id' => 'c-owner',
      'label' => 'Runner',
      'project_id' => $this->project->id(),
      'owner_user_id' => $owner->id(),
    ]);
    $path = '/bakers/runner/' . $runner->id() . '/delete';

    $this->container->get('current_user')->setAccount($owner);
    self::assertSame(200, $this->request($path)->getStatusCode());
    self::assertStringEndsWith($path, $runner->toUrl('delete-form')->toString());

    $this->container->get('current_user')->setAccount($guest);
    self::assertSame(403, $this->request($path)->getStatusCode());
    self::assertSame(301, $this->request('/bakers/conductor/' . $runner->id() . '/delete')->getStatusCode());
  }

  /**
   * The relabelled entity types have no schema update pending.
   *
   * Only these types: the test installs no schema for the others.
   */
  public function testNoEntityUpdateIsPending(): void {
    $changes = $this->container->get('entity.definition_update_manager')->getChangeSummary();
    $relabelled = ['bb_conductor', 'bb_ticket', 'bb_run', 'bb_machine', 'bb_project'];
    self::assertSame([], array_intersect_key($changes, array_flip($relabelled)));
  }

  /**
   * Runs a request through the real HTTP kernel.
   */
  private function request(string $path, string $method = 'GET'): Response {
    $response = $this->container->get('http_kernel')->handle(Request::create($path, $method));
    $this->container->get('request_stack')->pop();
    return $response;
  }

  /**
   * The Location header without scheme and host.
   */
  private function locationPath(Response $response): string {
    $location = (string) $response->headers->get('Location');
    return (string) preg_replace('#^https?://[^/]+#', '', $location);
  }

  /**
   * Creates a user holding exactly the given permissions.
   *
   * @param string $name
   *   The user name, also used to derive a dedicated role id.
   * @param array<string> $permissions
   *   The permissions to grant on that role.
   */
  private function createAccount(string $name, array $permissions): UserInterface {
    $role_id = 'r_' . $name;
    $this->container->get('entity_type.manager')->getStorage('user_role')
      ->create(['id' => $role_id, 'label' => $role_id])->save();
    if ($permissions !== []) {
      Role::load($role_id)->grantPermissions($permissions)->save();
    }
    $user = $this->container->get('entity_type.manager')->getStorage('user')
      ->create(['name' => $name, 'status' => 1, 'roles' => [$role_id]]);
    self::assertInstanceOf(UserInterface::class, $user);
    $user->save();
    return $user;
  }

  /**
   * Creates and saves an entity of the given type.
   *
   * @param string $entity_type_id
   *   The entity type to create.
   * @param array<string, mixed> $values
   *   The field values.
   */
  private function create(string $entity_type_id, array $values): ContentEntityInterface {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage($entity_type_id)
      ->create($values);
    self::assertInstanceOf(ContentEntityInterface::class, $entity);
    $entity->save();
    return $entity;
  }

}
