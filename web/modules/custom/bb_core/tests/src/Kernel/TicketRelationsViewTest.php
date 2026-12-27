<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\bb_core\Entity\BbTerm;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\user\UserInterface;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The inspector's sub-tickets and deployments, rendered by views.
 *
 * Same records and order as the computed `sub_tickets` and `deployments`
 * fields, limited to the tickets query access lets the viewer read.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TicketRelationsViewTest extends KernelTestBase {

  use OgScopeFixtureTrait;
  use ProjectsViewTestTrait;
  use TicketNavigationViewsTrait;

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
  private BbTicketInterface $ticket;

  /**
   * The project of the ticket.
   */
  private ContentEntityInterface $project;

  /**
   * The `ship` ticket type.
   */
  private BbTerm $ship;

  /**
   * A workspace lead who sees the project.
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
      'bb_comment', 'bb_term', 'bb_environment', 'path_alias',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user', 'views']);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $this->config('system.theme')->set('default', 'bb_theme')->save();
    $this->installOgScopeFixture();
    // User 1 bypasses every access check; consume that uid.
    $this->account('root');

    $workspace = $this->create('bb_workspace', ['name' => 'bakers.build', 'slug' => 'bakers']);
    $group = $this->create('bb_group', ['name' => 'Group', 'workspace_id' => $workspace->id()]);
    $team = $this->create('bb_team', ['name' => 'Crew', 'workspace_id' => $workspace->id()]);
    $this->project = $this->create('bb_project', [
      'name' => 'Main',
      'key' => 'BB',
      'group_id' => $group->id(),
      'teams' => [$team->id()],
    ]);
    $ship = BbTerm::create(['vid' => 'type', 'name' => 'ship', 'workspace_id' => $workspace->id()]);
    $ship->save();
    $this->ship = $ship;
    $ticket = $this->ticket();
    assert($ticket instanceof BbTicketInterface);
    $this->ticket = $ticket;

    $this->member = $this->account('member');
    $this->addMembership($workspace, $this->member, ['lead']);
    $this->outsider = $this->account('outsider');

    $this->installShippedView('views.view.ticket_relations');
    $this->container->get('account_switcher')->switchTo($this->member);
  }

  /**
   * Sub-tickets come by priority, then creation, then id.
   */
  public function testSubTicketsComeByPriorityThenCreation(): void {
    $late = $this->ticket(['parent_id' => $this->ticket->id(), 'priority' => 2, 'created' => 1000]);
    $first = $this->ticket(['parent_id' => $this->ticket->id(), 'priority' => 1, 'created' => 3000]);
    $tie = $this->ticket(['parent_id' => $this->ticket->id(), 'priority' => 2, 'created' => 1000]);
    $this->ticket(['priority' => 1]);

    self::assertSame(
      [$first->id(), $late->id(), $tie->id()],
      $this->viewResultIds('ticket_relations', [(string) $this->ticket->id()], 'sub_tickets'),
    );
  }

  /**
   * Deployments are the ship tickets carrying the ticket, oldest first.
   */
  public function testDeploymentsAreTheShipTicketsCarryingTheTicket(): void {
    $carrying = ['ticket_type' => $this->ship->id(), 'referenced_tickets' => [$this->ticket->id()]];
    $newer = $this->ticket(['created' => 2000] + $carrying);
    $older = $this->ticket(['created' => 1000] + $carrying);
    $this->ticket(['referenced_tickets' => [$this->ticket->id()]]);
    $this->ticket(['ticket_type' => $this->ship->id()]);

    self::assertSame(
      [$older->id(), $newer->id()],
      $this->viewResultIds('ticket_relations', [(string) $this->ticket->id()], 'deployments'),
    );
  }

  /**
   * A viewer outside the workspace sees neither list.
   */
  public function testAnOutsiderSeesNoRelations(): void {
    $this->ticket(['parent_id' => $this->ticket->id()]);
    $this->ticket(['ticket_type' => $this->ship->id(), 'referenced_tickets' => [$this->ticket->id()]]);
    $this->container->get('account_switcher')->switchTo($this->outsider);

    $argument = [(string) $this->ticket->id()];
    self::assertSame([], $this->viewResultIds('ticket_relations', $argument, 'sub_tickets'));
    self::assertSame([], $this->viewResultIds('ticket_relations', $argument, 'deployments'));
  }

  /**
   * The child table lists exactly the given tickets, as the list's table.
   *
   * Priority, then creation, as the sub-tickets; the columns are the project
   * list's without Runner and Updated, and each row names its state.
   */
  public function testChildTicketsShowAsTheListTable(): void {
    $late = $this->ticket(['priority' => 2, 'created' => 1000, 'state' => 'done']);
    $first = $this->ticket(['priority' => 1, 'created' => 3000]);
    $this->ticket(['priority' => 1]);
    $ids = $late->id() . '+' . $first->id();

    self::assertSame([$first->id(), $late->id()], $this->viewResultIds('ticket_relations', [$ids], 'child_tickets'));

    $view = Views::getView('ticket_relations');
    self::assertNotNull($view);
    $build = $view->buildRenderable('child_tickets', [$ids]);
    self::assertIsArray($build);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    self::assertStringContainsString('data-component-id="bb_theme:table"', $html);
    foreach (['Ticket', 'State', 'Assignee'] as $column) {
      self::assertMatchesRegularExpression('#<th[^>]*>\s*' . $column . '\s*</th>#', $html, $column);
    }
    self::assertStringNotContainsString('Runner', $html);
    self::assertStringNotContainsString('>Updated<', $html, 'The table fits the main column.');
    self::assertStringContainsString('Done', $html, 'A finished child names its state.');
  }

  /**
   * The child table pages at the project list's size and keeps its rail.
   *
   * Closed tickets are rows like any other. The rail is the project list's:
   * a run problem draws `attention`, a ticket in review alone none, and a
   * finished one only its state badge.
   */
  public function testChildTicketsPageAndCarryTheListRail(): void {
    $review = $this->ticket(['priority' => 1, 'state' => 'review']);
    $done = $this->ticket(['priority' => 1, 'state' => 'done']);
    $failed = $this->ticket(['priority' => 1, 'state' => 'review']);
    // Stored as the health check would, the project list's run problem.
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_ticket');
    self::assertInstanceOf(SqlContentEntityStorage::class, $storage);
    $this->container->get('database')->update($storage->getDataTable() ?: $storage->getBaseTable())
      ->fields(['health' => 'critical', 'health_reason' => 'run_failed'])
      ->condition('id', $failed->id())
      ->execute();
    $storage->resetCache([$failed->id()]);
    $ids = [$review->id(), $done->id(), $failed->id()];
    for ($i = 0; $i < 18; $i++) {
      $ids[] = $this->ticket(['priority' => 3])->id();
    }
    $argument = [implode('+', $ids)];

    $page = $this->viewResultIds('ticket_relations', $argument, 'child_tickets');
    self::assertCount(20, $page, 'The project list page size.');
    self::assertSame([$review->id(), $done->id(), $failed->id()], array_slice($page, 0, 3), 'Closed tickets are listed.');

    $view = Views::getView('ticket_relations');
    self::assertNotNull($view);
    $build = $view->buildRenderable('child_tickets', $argument);
    self::assertIsArray($build);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    self::assertStringContainsString('data-component-id="bb_theme:pager"', $html, 'A second page is reachable.');
    self::assertSame(1, substr_count($html, 'bg-state-attention-mark'), 'Only the run problem has a rail.');
  }

  /**
   * Sub-tickets offer "Show in list →", the parent-filtered list with closed.
   */
  public function testSubTicketsOfferShowInList(): void {
    $this->installTicketNavigationViews();
    $this->container->get('router.builder')->rebuild();
    self::assertStringNotContainsString('Show in list', $this->renderDisplay('sub_tickets'), 'No sub-tickets, no link.');

    $this->ticket(['parent_id' => $this->ticket->id()]);
    $expected = Url::fromRoute(
      'view.tickets.project_tickets',
      ['bb_project' => $this->project->id()],
      ['query' => ['parent' => $this->ticket->getIdentifier(), 'closed' => 'all']],
    )->toString();
    $html = $this->renderDisplay('sub_tickets');
    self::assertStringContainsString('Sub-tickets', $html);
    self::assertStringContainsString('Show in list →', $html);
    self::assertStringContainsString(htmlspecialchars($expected), $html);
  }

  /**
   * Each sub-ticket links to its own page.
   */
  public function testSubTicketRowsLinkTheirTickets(): void {
    $this->installTicketNavigationViews();
    $this->container->get('router.builder')->rebuild();
    $child = $this->ticket(['parent_id' => $this->ticket->id()]);

    self::assertStringContainsString('href="' . $child->toUrl()->toString() . '"', $this->renderDisplay('sub_tickets'));
  }

  /**
   * Deployments are labelled and show their environments.
   */
  public function testDeploymentsShowTheirEnvironments(): void {
    $production = $this->create('bb_environment', ['name' => 'production', 'project_id' => $this->project->id()]);
    $deployment = $this->ticket([
      'ticket_type' => $this->ship->id(),
      'referenced_tickets' => [$this->ticket->id()],
      'environments' => [$production->id()],
    ]);
    assert($deployment instanceof BbTicketInterface);

    $html = $this->renderDisplay('deployments');
    self::assertStringContainsString('Deployed to', $html);
    self::assertStringContainsString('production', $html);
    self::assertStringContainsString($deployment->getIdentifier(), $html);
  }

  /**
   * Each display caches by the ticket list tag and the viewer's access.
   */
  public function testDisplaysCarryListTagsAndAccessContexts(): void {
    foreach (['sub_tickets', 'deployments'] as $display_id) {
      $view = Views::getView('ticket_relations');
      self::assertNotNull($view);
      $build = $view->buildRenderable($display_id, [(string) $this->ticket->id()]);
      self::assertIsArray($build);
      $this->container->get('renderer')->renderInIsolation($build);
      self::assertContains('bb_ticket_list', $build['#cache']['tags'] ?? [], $display_id);
      self::assertContains('user', $build['#cache']['contexts'] ?? [], $display_id);
      self::assertContains('user.permissions', $build['#cache']['contexts'] ?? [], $display_id);
    }
  }

  /**
   * Renders one display for the ticket.
   */
  private function renderDisplay(string $display_id): string {
    $this->installRowViewMode('bb_ticket', 'list_item_compact');
    $this->installRowViewMode('bb_ticket', 'chip');
    $view = Views::getView('ticket_relations');
    self::assertNotNull($view);
    $build = $view->buildRenderable($display_id, [(string) $this->ticket->id()]);
    self::assertIsArray($build);
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Creates a ticket of the project.
   *
   * @param array<string, mixed> $values
   *   Further values.
   */
  private function ticket(array $values = []): ContentEntityInterface {
    return $this->create('bb_ticket', $values + [
      'title' => 'Ticket ' . $this->randomMachineName(),
      'state' => 'todo',
      'workflow' => 'bb_work',
      'project_id' => $this->project->id(),
    ]);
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
