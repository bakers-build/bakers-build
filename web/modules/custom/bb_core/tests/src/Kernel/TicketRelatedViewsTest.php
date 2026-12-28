<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\UserInterface;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Route;

/**
 * The ticket's related-record lists, rendered by views.
 *
 * Run history, handoffs and the latest summary list the same records, in the
 * same order and limit, as the computed fields they replace, and only the
 * records query access lets the viewer see.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TicketRelatedViewsTest extends KernelTestBase {

  use OgScopeFixtureTrait;
  use ProjectsViewTestTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og', 'island', 'link', 'text', 'filter', 'markdown_easy', 'views',
    'block', 'path_alias',
    'better_exposed_filters', 'ui_patterns', 'ui_patterns_views',
    'ui_patterns_field', 'ui_patterns_field_formatters',
    'display_builder', 'display_builder_views', 'display_builder_entity_view',
    'bb_core',
  ];

  /**
   * The ticket under test.
   */
  private ContentEntityInterface $ticket;

  /**
   * Another ticket of the same project.
   */
  private ContentEntityInterface $other;

  /**
   * A ticket of another workspace whose id equals the member's project id.
   */
  private ContentEntityInterface $foreign;

  /**
   * A workspace lead who sees both tickets.
   */
  private UserInterface $member;

  /**
   * A viewer outside the workspace.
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
      'bb_comment',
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
    // Ticket ids must differ from project ids, or a scope condition mapped
    // onto the wrong column passes by accident.
    $elsewhere = $this->create('bb_workspace', ['name' => 'Elsewhere', 'slug' => 'elsewhere']);
    $foreign_group = $this->create('bb_group', ['name' => 'Other', 'workspace_id' => $elsewhere->id()]);
    $foreign_project = $this->create('bb_project', [
      'name' => 'Other',
      'key' => 'OT',
      'group_id' => $foreign_group->id(),
    ]);
    $this->foreign = $this->ticket($foreign_project);
    self::assertSame((string) $project->id(), (string) $this->foreign->id());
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
   * Run history lists the ticket's runs, newest first.
   */
  public function testRunHistoryListsTheTicketsRunsNewestFirst(): void {
    $old = $this->createRun($this->ticket, 1000);
    $new = $this->createRun($this->ticket, 2000);
    $tie = $this->createRun($this->ticket, 2000);
    $this->createRun($this->other, 3000);

    self::assertSame(
      [$tie->id(), $new->id(), $old->id()],
      $this->viewResultIds('ticket_runs', [(string) $this->ticket->id()], 'ticket_runs'),
    );
  }

  /**
   * The handoffs are every published non-summary comment, oldest first.
   */
  public function testHandoffsExcludeSummariesOldestFirst(): void {
    $spec = $this->comment($this->ticket, 'spec', 2000);
    $this->comment($this->ticket, 'summary', 2500);
    $plan = $this->comment($this->ticket, 'plan', 3000);
    $note = $this->comment($this->ticket, 'comment', 1000);
    $this->comment($this->ticket, 'comment', 1500, ['status' => 0]);
    $this->comment($this->other, 'spec', 500);

    self::assertSame(
      [$note->id(), $spec->id(), $plan->id()],
      $this->viewResultIds('ticket_comments', [(string) $this->ticket->id()], 'handoffs'),
    );
  }

  /**
   * The latest summary is the single newest published summary.
   */
  public function testLatestSummaryIsTheNewestSummary(): void {
    $this->comment($this->ticket, 'summary', 1000);
    $newest = $this->comment($this->ticket, 'summary', 3000);
    $this->comment($this->ticket, 'summary', 4000, ['status' => 0]);
    $this->comment($this->ticket, 'spec', 5000);
    $this->comment($this->other, 'summary', 6000);

    self::assertSame([$newest->id()], $this->viewResultIds('ticket_comments', [(string) $this->ticket->id()], 'latest_summary'));
  }

  /**
   * Without a summary the latest-summary display renders nothing.
   */
  public function testLatestSummaryIsEmptyWithoutSummary(): void {
    $this->comment($this->ticket, 'spec', 1000);

    self::assertSame([], $this->viewResultIds('ticket_comments', [(string) $this->ticket->id()], 'latest_summary'));
  }

  /**
   * On the ticket and the run page, the argument comes from the route.
   */
  public function testTheArgumentIsTheRoutesTicket(): void {
    $summary = $this->comment($this->ticket, 'summary', 1000);
    $this->comment($this->other, 'summary', 2000);
    $run = $this->createRun($this->ticket, 1000);

    $this->onRoute('bb_ticket', $this->ticket);
    self::assertSame([$summary->id()], $this->viewResultIds('ticket_comments', [], 'latest_summary'));
    $this->onRoute('bb_run', $run);
    self::assertSame([$summary->id()], $this->viewResultIds('ticket_comments', [], 'run_latest_summary'));
    self::assertSame([], $this->viewResultIds('ticket_comments', [], 'latest_summary'), 'No ticket on the route lists nothing.');
  }

  /**
   * The member's scope follows the record's ticket, not the ticket id.
   */
  public function testScopeFollowsTheRecordsTicket(): void {
    $this->createRun($this->foreign, 1000);
    $this->comment($this->foreign, 'spec', 1000);
    $own = $this->createRun($this->ticket, 1000);

    $argument = [(string) $this->foreign->id()];
    self::assertSame([], $this->viewResultIds('ticket_runs', $argument, 'ticket_runs'));
    self::assertSame([], $this->viewResultIds('ticket_comments', $argument, 'handoffs'));
    self::assertSame([$own->id()], $this->viewResultIds('ticket_runs', [(string) $this->ticket->id()], 'ticket_runs'));
  }

  /**
   * A viewer outside the workspace sees none of the ticket's records.
   */
  public function testAnOutsiderSeesNoRecords(): void {
    $this->createRun($this->ticket, 1000);
    $this->comment($this->ticket, 'spec', 1000);
    $this->comment($this->ticket, 'summary', 2000);
    $this->container->get('account_switcher')->switchTo($this->outsider);

    $argument = [(string) $this->ticket->id()];
    self::assertSame([], $this->viewResultIds('ticket_runs', $argument, 'ticket_runs'));
    self::assertSame([], $this->viewResultIds('ticket_comments', $argument, 'handoffs'));
    self::assertSame([], $this->viewResultIds('ticket_comments', $argument, 'latest_summary'));
  }

  /**
   * Previous and next are the nearest comments of the route comment's ticket.
   */
  public function testNeighborsAreTheNearestCommentsOfTheTicket(): void {
    $first = $this->comment($this->ticket, 'spec', 100);
    $middle = $this->comment($this->ticket, 'summary', 200);
    $last = $this->comment($this->ticket, 'handoff-v3', 300);
    $single = $this->comment($this->other, 'spec', 250);

    self::assertSame([[], [$middle->id()]], $this->neighbors($first));
    self::assertSame([[$first->id()], [$last->id()]], $this->neighbors($middle));
    self::assertSame([[$middle->id()], []], $this->neighbors($last));
    self::assertSame([[], []], $this->neighbors($single));
  }

  /**
   * Equal creation times order by id.
   */
  public function testNeighborsTieOnId(): void {
    $a = $this->comment($this->ticket, 'spec', 500);
    $b = $this->comment($this->ticket, 'summary', 500);
    $c = $this->comment($this->ticket, 'test', 500);

    self::assertSame([[], [$b->id()]], $this->neighbors($a));
    self::assertSame([[$a->id()], [$c->id()]], $this->neighbors($b));
    self::assertSame([[$b->id()], []], $this->neighbors($c));
  }

  /**
   * A comment the viewer may not read is skipped, and an outsider gets none.
   */
  public function testNeighborsSkipHiddenComments(): void {
    $first = $this->comment($this->ticket, 'spec', 100);
    $this->comment($this->ticket, 'comment', 200, ['status' => 0, 'author' => $this->outsider->id()]);
    $own_draft = $this->comment($this->ticket, 'comment', 250, ['status' => 0]);
    $last = $this->comment($this->ticket, 'test', 300);

    self::assertSame([[], [$own_draft->id()]], $this->neighbors($first));
    self::assertSame([[$own_draft->id()], []], $this->neighbors($last));
    $this->container->get('account_switcher')->switchTo($this->outsider);
    self::assertSame([[], []], $this->neighbors($first));
  }

  /**
   * Each display caches by its list tags and the viewer's access.
   */
  public function testDisplaysCarryListTagsAndAccessContexts(): void {
    // Previous and next read their comment from the route.
    $this->onRoute('bb_comment', $this->comment($this->ticket, 'spec', 1000));
    foreach ([
      ['ticket_runs', 'ticket_runs', 'bb_run_list'],
      ['ticket_comments', 'handoffs', 'bb_comment_list'],
      ['ticket_comments', 'latest_summary', 'bb_comment_list'],
      ['ticket_comments', 'run_latest_summary', 'bb_comment_list'],
      ['ticket_comments', 'reviews', 'bb_comment_list'],
      ['ticket_comments', 'previous', 'bb_comment_list'],
      ['ticket_comments', 'next', 'bb_comment_list'],
    ] as [$view_id, $display_id, $tag]) {
      $view = Views::getView($view_id);
      self::assertNotNull($view);
      $view->setDisplay($display_id);
      $view->setArguments([(string) $this->ticket->id()]);
      $build = $view->buildRenderable($display_id, [(string) $this->ticket->id()]);
      self::assertIsArray($build);
      $this->container->get('renderer')->renderInIsolation($build);
      self::assertContains($tag, $build['#cache']['tags'] ?? [], "$view_id:$display_id");
      self::assertContains('user.permissions', $build['#cache']['contexts'] ?? [], "$view_id:$display_id");
      self::assertContains('user', $build['#cache']['contexts'] ?? [], "$view_id:$display_id");
    }
  }

  /**
   * The previous and next display rows on the comment's page.
   *
   * @return array{0: array<int, string>, 1: array<int, string>}
   *   Previous ids, next ids.
   */
  private function neighbors(ContentEntityInterface $comment): array {
    $this->onRoute('bb_comment', $comment);
    try {
      return [
        $this->viewResultIds('ticket_comments', [], 'previous'),
        $this->viewResultIds('ticket_comments', [], 'next'),
      ];
    }
    finally {
      $this->container->get('request_stack')->pop();
    }
  }

  /**
   * Puts a request for the entity's page on the stack.
   */
  private function onRoute(string $parameter, ContentEntityInterface $entity): void {
    $request = Request::create('/' . $parameter . '/' . $entity->id());
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'test.' . $parameter);
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, new Route('/' . $parameter . '/{' . $parameter . '}'));
    $request->attributes->set($parameter, $entity);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
  }

  /**
   * Creates a ticket of the project.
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
   * Creates a run of the ticket at a creation time.
   */
  private function createRun(ContentEntityInterface $ticket, int $created): ContentEntityInterface {
    return $this->create('bb_run', ['ticket_id' => $ticket->id(), 'created' => $created]);
  }

  /**
   * Creates a comment of a type on the ticket.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $ticket
   *   The ticket.
   * @param string $type
   *   The comment type.
   * @param int $created
   *   The creation time.
   * @param array<string, mixed> $values
   *   Further values.
   */
  private function comment(ContentEntityInterface $ticket, string $type, int $created, array $values = []): ContentEntityInterface {
    $published = $values['status'] ?? 1;
    unset($values['status']);
    $comment = $this->create('bb_comment', $values + [
      'ticket_id' => $ticket->id(),
      'author' => $this->member->id(),
      'body' => ['value' => $type, 'format' => 'bb_rich'],
      'type' => $type,
      'created' => $created,
    ]);
    if (!$published) {
      // A legacy comment is published on create; unpublish it afterwards.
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
   *   The field values.
   */
  private function create(string $entity_type_id, array $values): ContentEntityInterface {
    $entity = $this->container->get('entity_type.manager')->getStorage($entity_type_id)->create($values);
    self::assertInstanceOf(ContentEntityInterface::class, $entity);
    $entity->save();
    return $entity;
  }

  /**
   * Creates a user with a role of its own and no site-wide permission.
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
