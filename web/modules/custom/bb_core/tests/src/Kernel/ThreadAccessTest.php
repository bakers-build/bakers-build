<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Routing\RouteMatch;
use Drupal\KernelTests\KernelTestBase;
use Drupal\bb_core\Entity\BbThread;
use Drupal\bb_core\Entity\ThreadRun;
use Drupal\bb_core\Entity\TicketRun;
use Drupal\user\UserInterface;
use Drupal\views\Entity\View;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Who reads a thread and its runs, and who changes them.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ThreadAccessTest extends KernelTestBase {

  use WorkspaceReadScopeTestTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image', 'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'filter', 'field', 'og', 'views', 'serialization', 'jsonapi', 'bb_core',
  ];

  /**
   * The owner of the runner in workspace A.
   */
  private UserInterface $owner;

  /**
   * One thread per workspace side.
   *
   * @var array<string, \Drupal\Core\Entity\ContentEntityInterface>
   */
  private array $threads = [];

  /**
   * One thread run per workspace side.
   *
   * @var array<string, \Drupal\Core\Entity\ContentEntityInterface>
   */
  private array $runs = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installReadScopeEnvironment();
    $this->installConfig(['jsonapi']);
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    $this->buildTwoWorkspaceWorld();
    $this->owner = $this->seated('north-contributor', 'contributor', ['register bakers conductor']);
    $this->fixture('a', 'bb_conductor')->set('owner_user_id', $this->owner->id())->save();
    foreach (['b', 'a'] as $side) {
      $this->threads[$side] = $this->createEntity('bb_thread', [
        'title' => "thread-$side",
        'project_id' => $this->fixture($side, 'bb_project')->id(),
        'conductor_id' => $this->fixture($side, 'bb_conductor')->id(),
        'owner_user_id' => $this->fixture($side, 'bb_conductor')->get('owner_user_id')->target_id,
      ]);
      $this->runs[$side] = $this->createEntity('bb_run', [
        'type' => 'thread',
        'thread_id' => $this->threads[$side]->id(),
        'conductor_id' => $this->fixture($side, 'bb_conductor')->id(),
        'owner_user_id' => $this->fixture($side, 'bb_conductor')->get('owner_user_id')->target_id,
        'state' => 'running',
      ]);
    }
  }

  /**
   * Everyone in the project reads its threads and their runs, nobody else.
   */
  public function testReadingFollowsTheProject(): void {
    foreach (['contributor', 'guest'] as $rank) {
      $member = $this->seated("member-$rank", $rank);
      self::assertSame([(int) $this->threads['a']->id()], $this->queryIdsAs('bb_thread', $member), $rank);
      $runs = $this->queryIdsAs('bb_run', $member);
      self::assertContains((int) $this->runs['a']->id(), $runs, $rank);
      self::assertNotContains((int) $this->runs['b']->id(), $runs, $rank);
      foreach ([$this->threads, $this->runs] as $sides) {
        self::assertTrue($sides['a']->access('view', $member), $rank);
        self::assertFalse($sides['b']->access('view', $member), $rank);
      }
      foreach (['title', 'conductor_id', 'state'] as $field) {
        self::assertTrue($this->threads['a']->get($field)->access('view', $member), "$rank $field");
      }
    }
    $outsider = $this->createAccount('outsider');
    self::assertSame([], $this->queryIdsAs('bb_thread', $outsider));
    self::assertSame([], $this->queryIdsAs('bb_run', $outsider));
  }

  /**
   * A View over runs has the same scope as an entity query.
   */
  public function testViewOfRunsFollowsTheProject(): void {
    View::create([
      'id' => 'thread_runs_test',
      'base_table' => 'bb_run',
      'display' => ['default' => ['id' => 'default', 'display_plugin' => 'default', 'display_options' => []]],
    ])->save();
    $this->container->get('current_user')->setAccount($this->seated('member', 'contributor'));
    $view = Views::getView('thread_runs_test');
    self::assertNotNull($view);
    $view->execute();
    $ids = array_map(static fn ($row): int => (int) $row->_entity->id(), $view->result);

    self::assertContains((int) $this->runs['a']->id(), $ids);
    self::assertNotContains((int) $this->runs['b']->id(), $ids);
  }

  /**
   * No entity write of a thread is open, not even to an administrator.
   */
  public function testNobodyWritesThreadsDirectly(): void {
    $handler = $this->container->get('entity_type.manager')->getAccessControlHandler('bb_thread');
    foreach ($this->everyone() as $name => $account) {
      foreach (['update', 'delete'] as $operation) {
        self::assertFalse($this->threads['a']->access($operation, $account), "$name $operation");
      }
      self::assertFalse($handler->createAccess(NULL, $account), "$name create");
      foreach (['state', 'labels'] as $field) {
        self::assertFalse($this->threads['a']->get($field)->access('edit', $account), "$name $field");
      }
      [$status] = $this->jsonApi($account, 'PATCH', '/jsonapi/bb_thread/bb_thread/' . $this->threads['a']->uuid(), [
        'data' => [
          'type' => 'bb_thread--bb_thread',
          'id' => $this->threads['a']->uuid(),
          'relationships' => ['labels' => ['data' => []]],
        ],
      ]);
      self::assertSame(403, $status, "$name labels by JSON:API");
    }
  }

  /**
   * Only the runner's owner changes a thread's run; nobody makes one directly.
   */
  public function testOnlyTheRunnersOwnerChangesThreadRuns(): void {
    $handler = $this->container->get('entity_type.manager')->getAccessControlHandler('bb_run');
    foreach ($this->everyone() as $name => $account) {
      self::assertSame($name === 'owner', $this->runs['a']->access('update', $account), $name);
      self::assertFalse($this->runs['a']->access('delete', $account), "$name delete");
      self::assertFalse($handler->createAccess('thread', $account), "$name create");
    }
    self::assertTrue($this->runs['a']->get('state')->access('edit', $this->owner));
  }

  /**
   * A JSON:API filter finds the project's threads and runs, no others.
   */
  public function testFilteredReadsFollowTheProject(): void {
    $member = $this->seated('member', 'guest', ['access content']);
    foreach (['a', 'b'] as $side) {
      foreach ([
        '/jsonapi/bb_thread/bb_thread' => ['title' => "thread-$side"],
        '/jsonapi/bb_run/thread' => ['thread_id.title' => "thread-$side"],
      ] as $path => $filter) {
        [$status, $document] = $this->jsonApi($member, 'GET', $path . '?' . http_build_query(['filter' => $filter]));
        self::assertSame(200, $status);
        self::assertCount($side === 'a' ? 1 : 0, $document['data'], "$path $side");
      }
    }
  }

  /**
   * The runner's query for a thread's earlier runs, which tells a resume.
   */
  public function testOwnerReadsTheRunsOfOneThreadInOrder(): void {
    $first = $this->runs['a'];
    $first->set('agent', 'claude')->set('worktree_path', '/work/thread')->save();
    $later = [];
    // A run of another thread of the same runner lies between them.
    $other = $this->threads['a']->createDuplicate();
    $other->save();
    foreach ([$this->threads['a'], $other, $this->threads['a']] as $thread) {
      $run = ThreadRun::create([
        'type' => 'thread',
        'thread_id' => $thread->id(),
        'conductor_id' => $first->get('conductor_id')->target_id,
        'owner_user_id' => $this->owner->id(),
        'state' => 'done',
      ]);
      $run->save();
      if ($thread !== $other) {
        $later[] = $run->uuid();
      }
    }
    $read = function (int $after): array {
      [$status, $document] = $this->jsonApi($this->owner, 'GET', '/jsonapi/bb_run/thread?' . http_build_query([
        'filter' => [
          'thread' => ['condition' => ['path' => 'thread_id.id', 'operator' => '=', 'value' => $this->threads['a']->uuid()]],
          'after' => ['condition' => ['path' => 'drupal_internal__id', 'operator' => '>', 'value' => $after]],
        ],
        'fields' => ['bb_run--thread' => 'drupal_internal__id,agent,worktree_path'],
        'sort' => 'drupal_internal__id',
        'page' => ['limit' => 50],
      ]));
      self::assertSame(200, $status);
      return $document['data'];
    };

    $rows = $read(0);
    self::assertSame([$first->uuid(), ...$later], array_column($rows, 'id'));
    self::assertSame([
      'drupal_internal__id' => (int) $first->id(),
      'worktree_path' => '/work/thread',
      'agent' => 'claude',
    ], $rows[0]['attributes']);
    self::assertSame($later, array_column($read((int) $first->id()), 'id'));
  }

  /**
   * A deleted ticket leaves its thread, which JSON:API reports without one.
   */
  public function testDeletedTicketLeavesItsThread(): void {
    $ticket = $this->fixture('a', 'bb_ticket');
    $this->threads['a']->set('ticket_id', $ticket->id())->save();
    $url = '/jsonapi/bb_thread/bb_thread/' . $this->threads['a']->uuid() . '?include=ticket_id';
    $member = $this->seated('member', 'guest', ['access content']);
    [, $document] = $this->jsonApi($member, 'GET', $url);
    self::assertSame($ticket->uuid(), $document['data']['relationships']['ticket_id']['data']['id']);

    $ticket->delete();
    [$status, $document] = $this->jsonApi($member, 'GET', $url);
    self::assertSame(200, $status);
    self::assertNull($document['data']['relationships']['ticket_id']['data']);
  }

  /**
   * An owner who left the project finds its thread runs no more.
   */
  public function testOwnerWithoutProjectFindsNoThreadRuns(): void {
    $run = $this->runs['a'];
    self::assertContains((int) $run->id(), $this->queryIdsAs('bb_run', $this->owner));

    $storage = $this->container->get('entity_type.manager')->getStorage('og_membership');
    $storage->delete($storage->loadByProperties(['uid' => $this->owner->id()]));
    $this->container->get('bb_core.workspace_read_scope')->reset();

    self::assertNotContains((int) $run->id(), $this->queryIdsAs('bb_run', $this->owner));
    self::assertFalse($run->access('view', $this->owner));
  }

  /**
   * A thread's run keeps its thread, runner and owner, whoever asks.
   *
   * Moved to another person's running thread, a run that ends would end it.
   */
  public function testThreadRunStaysOnItsThread(): void {
    $admin = $this->seated('admin-owner', 'lead', ['administer bakers', 'register bakers conductor']);
    $this->fixture('a', 'bb_conductor')->set('owner_user_id', $admin->id())->save();
    foreach ($this->threads as $thread) {
      $thread->set('state', 'running')->save();
    }
    $run = $this->container->get('entity_type.manager')->getStorage('bb_run')->loadUnchanged($this->runs['a']->id());
    self::assertInstanceOf(ThreadRun::class, $run);
    foreach (['thread_id', 'conductor_id', 'owner_user_id'] as $field) {
      self::assertFalse($run->get($field)->access('edit', $admin), $field);
    }

    [$status] = $this->jsonApi($admin, 'PATCH', '/jsonapi/bb_run/thread/' . $run->uuid(), [
      'data' => [
        'type' => 'bb_run--thread',
        'id' => $run->uuid(),
        'attributes' => ['state' => 'done'],
        'relationships' => [
          'thread_id' => ['data' => ['type' => 'bb_thread--bb_thread', 'id' => $this->threads['b']->uuid()]],
        ],
      ],
    ]);

    self::assertSame(403, $status);
    foreach ($this->threads as $side => $thread) {
      $stored = $this->container->get('entity_type.manager')->getStorage('bb_thread')->loadUnchanged($thread->id());
      self::assertInstanceOf(BbThread::class, $stored);
      self::assertSame('running', $stored->getThreadState(), $side);
    }
  }

  /**
   * A thread's run has no edit page, while its owner updates it by the API.
   */
  public function testThreadRunHasNoEditPage(): void {
    $access = $this->container->get('access_manager');
    $this->fixture('a', 'bb_workspace')->set('slug', 'north')->save();
    $parameters = static fn (ContentEntityInterface $run): array => ['bb_workspace' => 'north', 'bb_run' => $run->id()];
    $ticket_run = $this->fixture('a', 'bb_run');

    self::assertTrue($access->checkNamedRoute('entity.bb_run.edit_form', $parameters($ticket_run), $this->owner));
    self::assertFalse($access->checkNamedRoute('entity.bb_run.edit_form', $parameters($this->runs['a']), $this->owner));

    [$status, $document] = $this->jsonApi($this->owner, 'PATCH', '/jsonapi/bb_run/thread/' . $this->runs['a']->uuid(), [
      'data' => [
        'type' => 'bb_run--thread',
        'id' => $this->runs['a']->uuid(),
        'attributes' => ['worktree_path' => '/tmp/t'],
      ],
    ]);
    self::assertSame(200, $status);
    self::assertSame('/tmp/t', $document['data']['attributes']['worktree_path']);
  }

  /**
   * The runner's owner alone records where a run works; its readers see it.
   */
  public function testOnlyTheRunnersOwnerRecordsExecutorAndRuntime(): void {
    $member = $this->seated('member', 'guest', ['access content']);
    $values = ['executor' => 'herdr-core', 'runtime' => 'microsandbox'];
    foreach (['thread' => $this->runs['a'], 'ticket' => $this->fixture('a', 'bb_run')] as $bundle => $run) {
      $url = "/jsonapi/bb_run/$bundle/" . $run->uuid();
      $document = [
        'data' => ['type' => "bb_run--$bundle", 'id' => $run->uuid(), 'attributes' => $values],
      ];
      [$status, $read] = $this->jsonApi($member, 'GET', $url);
      self::assertSame(200, $status, $bundle);
      self::assertSame(['executor' => NULL, 'runtime' => NULL], array_intersect_key($read['data']['attributes'], $values), $bundle);

      [$status] = $this->jsonApi($member, 'PATCH', $url, $document);
      self::assertSame(403, $status, $bundle);
      [$status] = $this->jsonApi($this->owner, 'PATCH', $url, $document);
      self::assertSame(200, $status, $bundle);

      [, $read] = $this->jsonApi($member, 'GET', $url);
      self::assertSame($values, array_intersect_key($read['data']['attributes'], $values), $bundle);
    }
  }

  /**
   * The add page makes ticket runs, for an administrator only.
   */
  public function testRunAddPageMakesTicketRunsOnly(): void {
    $access = $this->container->get('access_manager');
    $this->fixture('a', 'bb_workspace')->set('slug', 'north')->save();
    foreach ($this->everyone() as $name => $account) {
      self::assertSame($name === 'admin', $access->checkNamedRoute('entity.bb_run.add_form', ['bb_workspace' => 'north'], $account), $name);
    }

    $route = $this->container->get('router.route_provider')->getRouteByName('entity.bb_run.add_form');
    $run = $this->container->get('entity_type.manager')->getFormObject('bb_run', 'add')
      ->getEntityFromRouteMatch(new RouteMatch('entity.bb_run.add_form', $route), 'bb_run');
    self::assertInstanceOf(TicketRun::class, $run);
  }

  /**
   * Sends a JSON:API request as the account.
   *
   * @param \Drupal\user\UserInterface $account
   *   The account.
   * @param string $method
   *   The HTTP method.
   * @param string $url
   *   The path and query.
   * @param array<string, mixed>|null $document
   *   The body.
   *
   * @return array{int, array<string, mixed>}
   *   The status code and the decoded answer.
   */
  private function jsonApi(UserInterface $account, string $method, string $url, ?array $document = NULL): array {
    $this->container->get('current_user')->setAccount($account);
    $this->container->get('bb_core.workspace_read_scope')->reset();
    $response = $this->container->get('http_kernel')->handle(Request::create($url, $method, [], [], [], [
      'CONTENT_TYPE' => 'application/vnd.api+json',
      'HTTP_ACCEPT' => 'application/vnd.api+json',
    ], $document === NULL ? NULL : json_encode($document, JSON_THROW_ON_ERROR)));
    $this->container->get('request_stack')->pop();
    return [$response->getStatusCode(), json_decode((string) $response->getContent(), TRUE) ?? []];
  }

  /**
   * The runner's owner, a lead of the workspace and an administrator.
   *
   * @return array<string, \Drupal\user\UserInterface>
   *   The accounts by role.
   */
  private function everyone(): array {
    return [
      'owner' => $this->owner,
      'lead' => $this->seated('north-lead', 'lead', ['register bakers conductor']),
      'admin' => $this->createAccount('admin', [
        'administer bakers', 'register bakers conductor',
        'create bb_run', 'update any bb_run', 'delete any bb_run',
      ]),
    ];
  }

  /**
   * An account with a rank in workspace A and a seat in its team.
   *
   * @param string $name
   *   The user name.
   * @param string $rank
   *   The workspace rank.
   * @param list<string> $permissions
   *   Site-wide permissions.
   */
  private function seated(string $name, string $rank, array $permissions = []): UserInterface {
    $account = $this->createAccount($name, $permissions);
    $this->addMembership($this->fixture('a', 'bb_workspace'), $account, [$rank]);
    $this->addMembership($this->fixture('a', 'bb_team'), $account);
    return $account;
  }

}
