<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\bb_core\Plugin\Menu\BbTicketCountTask;
use Drupal\user\UserInterface;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Route;

/**
 * The ticket's tabs: their order, the segment links and the tab counts.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TicketDetailTabsTest extends KernelTestBase {

  use OgScopeFixtureTrait;
  use ProjectsViewTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og', 'island', 'link', 'text', 'filter', 'markdown_easy', 'views',
    'block', 'path_alias',
    'better_exposed_filters', 'ui_patterns', 'ui_patterns_views',
    'ui_patterns_field', 'ui_patterns_field_formatters',
    'display_builder', 'display_builder_views', 'display_builder_entity_view',
    'bb_core', 'bb_activity',
  ];

  /**
   * The ticket whose tabs are read.
   */
  private ContentEntityInterface $ticket;

  /**
   * Another ticket of the same project.
   */
  private ContentEntityInterface $other;

  /**
   * A lead of the ticket's workspace.
   */
  private UserInterface $member;

  /**
   * An account outside the workspace.
   */
  private UserInterface $outsider;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_workspace', 'bb_group', 'bb_team',
      'bb_project', 'bb_machine', 'bb_conductor', 'bb_ticket', 'bb_thread', 'bb_run',
      'bb_comment', 'bb_activity',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installEntitySchema('path_alias');
    $this->installConfig(['system', 'user', 'views']);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $this->config('system.theme')->set('default', 'bb_theme')->save();
    $this->installOgScopeFixture();
    // User 1 bypasses every access check; consume that uid.
    $this->account('root');

    $workspace = $this->create('bb_workspace', ['name' => 'bakers.build', 'slug' => 'bakers']);
    $group = $this->create('bb_group', ['name' => 'Group', 'workspace_id' => $workspace->id()]);
    $team = $this->create('bb_team', ['name' => 'Crew', 'workspace_id' => $workspace->id()]);
    $project = $this->create('bb_project', [
      'name' => 'Main',
      'key' => 'BB',
      'group_id' => $group->id(),
      'teams' => [$team->id()],
    ]);
    $this->ticket = $this->ticket($project);
    $this->other = $this->ticket($project);

    $this->member = $this->account('member');
    $this->addMembership($workspace, $this->member, ['lead']);
    $this->outsider = $this->account('outsider');

    foreach (['bb_comment' => 'Comment', 'review' => 'Review'] as $id => $label) {
      $this->container->get('entity_type.manager')->getStorage('bb_comment_type')
        ->create(['id' => $id, 'label' => $label])->save();
    }
    $this->container->get('entity_type.bundle.info')->clearCachedBundles();
    $this->installShippedView('views.view.ticket_runs');
    $this->installShippedView('views.view.ticket_comments');
    $this->container->get('account_switcher')->switchTo($this->member);
  }

  /**
   * The ticket's tabs read Overview, Testing, Comments, Runs, Activity.
   */
  public function testTabOrder(): void {
    $tabs = array_filter(
      $this->container->get('plugin.manager.menu.local_task')->getDefinitions(),
      static fn (array $task): bool => $task['base_route'] === 'entity.bb_ticket.canonical',
    );
    uasort($tabs, static fn (array $a, array $b): int => $a['weight'] <=> $b['weight']);
    self::assertSame(
      ['Overview', 'Testing', 'Comments', 'Runs', 'Activity'],
      array_values(array_map(static fn (array $task): string => (string) $task['title'], $tabs)),
    );
  }

  /**
   * People lists what people wrote, Agents every handoff; counts equal rows.
   */
  public function testCommentAuthorsNarrowAndCountsEqualRows(): void {
    $spec = $this->comment('spec', 1000);
    $spec_newer = $this->comment('spec', 3000);
    $plan = $this->comment('plan', 2000);
    $said = $this->comment('comment', 2500);
    $this->comment('spec', 4000, 0);
    $this->comment('spec', 5000, 1, $this->other);

    [$ids, $items] = $this->tab('ticket_comments', 'comments', 'kind', []);
    self::assertSame([$spec_newer->id(), $said->id(), $plan->id(), $spec->id()], $ids, 'All lists every published comment, newest first.');
    self::assertSame(['All 4', 'People 1', 'Agents 3'], self::counted($items));
    self::assertTrue($items[0]['active']);

    [$ids, $items] = $this->tab('ticket_comments', 'comments', 'kind', ['kind' => 'agents']);
    self::assertSame([$spec_newer->id(), $plan->id(), $spec->id()], $ids, 'Agents is every kind People does not name.');
    self::assertSame(['All 4', 'People 1', 'Agents 3'], self::counted($items), 'Counts do not shrink with the picked position.');
    self::assertSame([FALSE, FALSE, TRUE], array_column($items, 'active'));

    [$ids] = $this->tab('ticket_comments', 'comments', 'kind', ['kind' => 'people']);
    self::assertSame([$said->id()], $ids);

    [$ids] = $this->tab('ticket_comments', 'comments', 'kind', ['kind' => 'agents', 'order' => 'oldest']);
    self::assertSame([$spec->id(), $plan->id(), $spec_newer->id()], $ids, 'Oldest first flips the order.');
  }

  /**
   * The run status positions group states; Failed lists the failed run alone.
   */
  public function testRunStatusPositions(): void {
    $this->createRun('done', 1000);
    $failed = $this->createRun('failed', 2000);
    $this->createRun('running', 3000);
    $this->createRun('claimed', 4000);

    [$ids, $items] = $this->tab('ticket_runs', 'runs', 'status', ['status' => 'failed']);
    self::assertSame([$failed->id()], $ids);
    self::assertSame(['All 4', 'Running 2', 'Failed 1', 'Done 1'], self::counted($items));
  }

  /**
   * The tab counts count what the reader may view.
   */
  public function testTabCountsRespectAccess(): void {
    $this->comment('spec', 1000);
    $this->comment('plan', 2000);
    $this->comment('plan', 3000, 0);
    $this->createRun('done', 1000);

    $comments = $this->task('view.ticket_comments.comments');
    $runs = $this->task('view.ticket_runs.runs');
    self::assertSame(2, $comments->count((int) $this->ticket->id()), 'Unpublished comments are not counted.');
    self::assertSame(1, $runs->count((int) $this->ticket->id()));

    $this->container->get('account_switcher')->switchTo($this->outsider);
    self::assertSame(0, $comments->count((int) $this->ticket->id()));
    self::assertSame(0, $runs->count((int) $this->ticket->id()));
  }

  /**
   * Runs a tab display on the ticket's page with a query.
   *
   * @param string $view_id
   *   The view.
   * @param string $display_id
   *   The tab display.
   * @param string $identifier
   *   The segment parameter.
   * @param array<string, string> $query
   *   The address's query.
   *
   * @return array{0: list<string>, 1: array<mixed>}
   *   The row ids and the segment links.
   */
  private function tab(string $view_id, string $display_id, string $identifier, array $query): array {
    $request = Request::create('/bakers/ticket/' . $this->ticket->id() . '/' . $display_id, 'GET', $query);
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'test.bb_ticket');
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, new Route('/bakers/ticket/{bb_ticket}/' . $display_id));
    $request->attributes->set('bb_ticket', $this->ticket);
    $request->attributes->set('_raw_variables', new InputBag(['bb_ticket' => (string) $this->ticket->id()]));
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $this->container->get('router.request_context')->fromRequest($request);

    $view = Views::getView($view_id);
    self::assertNotNull($view);
    $view->setRequest($request);
    $view->setDisplay($display_id);
    $view->setArguments(['bakers', (string) $this->ticket->id()]);
    $view->execute();
    $view->filter['bb_segment']->postExecute($view->result);
    $ids = array_values(array_map(static fn ($row): string => (string) $row->_entity->id(), $view->result));
    $items = $view->exposed_widgets[$identifier]['#slots']['content']['segments']['#props']['items'];
    $this->container->get('request_stack')->pop();
    return [$ids, $items];
  }

  /**
   * Each position as "label count".
   *
   * @param array<mixed> $items
   *   The segmented control items.
   *
   * @return list<string>
   *   The labels with their counts.
   */
  private static function counted(array $items): array {
    return array_values(array_map(static fn (array $item): string => $item['label'] . ' ' . $item['count'], $items));
  }

  /**
   * Creates the count task plugin of a tab.
   */
  private function task(string $id): BbTicketCountTask {
    $task = $this->container->get('plugin.manager.menu.local_task')->createInstance($id);
    self::assertInstanceOf(BbTicketCountTask::class, $task);
    return $task;
  }

  /**
   * Creates a ticket in a project.
   */
  private function ticket(ContentEntityInterface $project): ContentEntityInterface {
    return $this->create('bb_ticket', [
      'title' => 'Ticket ' . $this->randomMachineName(),
      'state' => 'todo',
      'workflow' => 'bb_work',
      'project_id' => $project->id(),
    ]);
  }

  /**
   * Creates a run of the ticket in a state.
   */
  private function createRun(string $state, int $created): ContentEntityInterface {
    return $this->create('bb_run', ['ticket_id' => $this->ticket->id(), 'state' => $state, 'created' => $created]);
  }

  /**
   * Creates a comment of a kind, published or not.
   */
  private function comment(string $type, int $created, int $published = 1, ?ContentEntityInterface $ticket = NULL): ContentEntityInterface {
    $comment = $this->create('bb_comment', [
      'ticket_id' => ($ticket ?? $this->ticket)->id(),
      'author' => $this->member->id(),
      'body' => ['value' => $type, 'format' => 'bb_rich'],
      'type' => $type,
      'created' => $created,
    ]);
    if (!$published) {
      $comment->set('status', 0)->save();
    }
    return $comment;
  }

  /**
   * Creates and saves an entity.
   *
   * @param string $entity_type_id
   *   The entity type.
   * @param array<string, mixed> $values
   *   The values.
   */
  private function create(string $entity_type_id, array $values): ContentEntityInterface {
    $entity = $this->container->get('entity_type.manager')->getStorage($entity_type_id)->create($values);
    self::assertInstanceOf(ContentEntityInterface::class, $entity);
    $entity->save();
    return $entity;
  }

  /**
   * Creates an account with a role of its own and no permission.
   */
  private function account(string $name): UserInterface {
    $role_id = 'r_' . $name;
    $this->container->get('entity_type.manager')->getStorage('user_role')
      ->create(['id' => $role_id, 'label' => $role_id])->save();
    $user = $this->container->get('entity_type.manager')->getStorage('user')
      ->create(['name' => $name, 'status' => 1, 'roles' => [$role_id]]);
    self::assertInstanceOf(UserInterface::class, $user);
    $user->save();
    return $user;
  }

}
