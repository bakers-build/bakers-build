<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\user\UserInterface;
use Drupal\views\Entity\View;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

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
    'link', 'text', 'filter', 'field', 'og', 'views', 'bb_core',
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
      self::assertFalse($this->threads['a']->get('state')->access('edit', $account), "$name state");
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
