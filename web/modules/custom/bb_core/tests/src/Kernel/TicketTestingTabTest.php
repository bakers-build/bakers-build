<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\UserInterface;
use Drupal\views\ViewExecutable;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Route;

/**
 * The ticket's Testing tab: the newest published testing instruction.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TicketTestingTabTest extends KernelTestBase {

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
    'bb_core',
  ];

  /**
   * The workspace of the ticket.
   */
  private ContentEntityInterface $workspace;

  /**
   * The ticket whose Testing tab is read.
   */
  private ContentEntityInterface $ticket;

  /**
   * The ticket's project.
   */
  private ContentEntityInterface $project;

  /**
   * A lead of the ticket's workspace.
   */
  private UserInterface $member;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_workspace', 'bb_group', 'bb_team',
      'bb_project', 'bb_machine', 'bb_conductor', 'bb_ticket', 'bb_thread', 'bb_run',
      'bb_comment', 'bb_term',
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

    $this->workspace = $this->create('bb_workspace', ['name' => 'bakers.build', 'slug' => 'bakers']);
    $group = $this->create('bb_group', ['name' => 'Group', 'workspace_id' => $this->workspace->id()]);
    $team = $this->create('bb_team', ['name' => 'Crew', 'workspace_id' => $this->workspace->id()]);
    $this->project = $this->create('bb_project', [
      'name' => 'Main',
      'key' => 'BB',
      'group_id' => $group->id(),
      'teams' => [$team->id()],
    ]);
    $this->ticket = $this->create('bb_ticket', [
      'title' => 'Ticket',
      'state' => 'todo',
      'workflow' => 'bb_work',
      'project_id' => $this->project->id(),
    ]);

    $this->member = $this->account('member');
    $this->addMembership($this->workspace, $this->member, ['lead']);

    foreach (['bb_comment' => 'Comment', 'review' => 'Review'] as $id => $label) {
      $this->container->get('entity_type.manager')->getStorage('bb_comment_type')
        ->create(['id' => $id, 'label' => $label])->save();
    }
    $this->container->get('entity_type.bundle.info')->clearCachedBundles();
    $this->installShippedView('views.view.ticket_comments');
    $this->installShippedView('views.view.ticket_testing');
    $this->container->get('router.builder')->rebuild();
    $this->container->get('account_switcher')->switchTo($this->member);
  }

  /**
   * The tab lists only the newest instruction.
   */
  public function testShowsNewestInstruction(): void {
    $this->comment('testing_instruction', 1000);
    $newest = $this->comment('testing_instruction', 3000);
    $this->comment('testing_instruction', 2000);

    self::assertSame([$newest->id()], $this->testingIds());
  }

  /**
   * Without an instruction the tab says there is nothing to test.
   */
  public function testEmptyText(): void {
    $view = $this->testingView();
    self::assertSame([], $view->result);
    $empty = $view->display_handler->renderArea('empty', TRUE);
    self::assertStringContainsString(
      'Nothing to test yet.',
      (string) $this->container->get('renderer')->renderInIsolation($empty),
    );
  }

  /**
   * An unpublished instruction is never shown, even when it is the newest.
   */
  public function testUnpublishedInstructionIsHidden(): void {
    $published = $this->comment('testing_instruction', 1000);
    $this->comment('testing_instruction', 2000, 0);

    self::assertSame([$published->id()], $this->testingIds());
  }

  /**
   * Comments of any other type are not instructions.
   */
  public function testOtherTypesIgnored(): void {
    $this->comment('summary', 1000);
    $this->comment('test', 2000);
    $this->comment('comment', 3000);

    self::assertSame([], $this->testingIds());
  }

  /**
   * A guest reaches the tab exactly when they reach the Comments tab.
   */
  public function testGuestSeesTabLikeComments(): void {
    $instruction = $this->comment('testing_instruction', 1000);
    $guest = $this->account('guest');
    $this->addMembership($this->workspace, $guest, ['guest']);
    $this->seatOnProjectTeam($this->project, $guest);
    $outsider = $this->account('outsider');

    $access = $this->container->get('access_manager');
    $parameters = ['bb_workspace' => 'bakers', 'bb_ticket' => (string) $this->ticket->id()];
    foreach ([$guest, $outsider] as $account) {
      self::assertSame(
        $access->checkNamedRoute('view.ticket_comments.comments', $parameters, $account),
        $access->checkNamedRoute('view.ticket_testing.testing', $parameters, $account),
        $account->getAccountName() . ' reaches Testing exactly as Comments.',
      );
    }
    self::assertTrue($access->checkNamedRoute('view.ticket_testing.testing', $parameters, $guest));
    self::assertFalse($access->checkNamedRoute('view.ticket_testing.testing', $parameters, $outsider));

    $this->container->get('account_switcher')->switchTo($guest);
    self::assertSame([$instruction->id()], $this->testingIds(), 'The guest reads the instruction.');
  }

  /**
   * The tab opens only while the ticket is ready to test.
   */
  public function testTabNeedsReadyToTest(): void {
    $access = $this->container->get('access_manager');
    $parameters = ['bb_workspace' => 'bakers', 'bb_ticket' => (string) $this->ticket->id()];
    self::assertFalse($access->checkNamedRoute('view.ticket_testing.testing', $parameters, $this->member), 'No tab before the label.');
    self::assertTrue($access->checkNamedRoute('view.ticket_comments.comments', $parameters, $this->member), 'The ticket itself stays readable.');

    // A published testing instruction adds ready-to-test.
    $this->comment('testing_instruction', 1000);
    self::assertTrue($access->checkNamedRoute('view.ticket_testing.testing', $parameters, $this->member), 'The tab with the label.');
  }

  /**
   * Removing the label closes the tab again; the links stay stored.
   */
  public function testRemovingLabelHidesButKeepsLinks(): void {
    $links = [['uri' => 'https://bb-1.ddev.site/board', 'title' => 'Preview']];
    $this->ticket->set('links', $links)->save();
    $this->comment('testing_instruction', 1000);
    $ticket = $this->container->get('entity_type.manager')->getStorage('bb_ticket')->load($this->ticket->id());
    self::assertInstanceOf(ContentEntityInterface::class, $ticket);
    $access = $this->container->get('access_manager');
    $parameters = ['bb_workspace' => 'bakers', 'bb_ticket' => (string) $this->ticket->id()];
    self::assertTrue($access->checkNamedRoute('view.ticket_testing.testing', $parameters, $this->member));

    $ticket->set('labels', [])->save();
    self::assertFalse($access->checkNamedRoute('view.ticket_testing.testing', $parameters, $this->member));
    self::assertSame($links[0]['uri'], $ticket->get('links')->uri);
  }

  /**
   * The right column shows the Overview's Reviews block above the add-on card.
   */
  public function testSidebarShowsReviewsAboveAddonsCard(): void {
    $display = Yaml::decode((string) file_get_contents(
      dirname(DRUPAL_ROOT) . '/recipes/bakers/config/core.entity_view_display.bb_ticket.bb_ticket.testing_sidebar.yml',
    ));
    $sources = $display['third_party_settings']['display_builder']['sources'];
    self::assertSame(['zone_reviews', 'ticket_testing_addons_card'], array_column($sources, 'node_id'), 'Reviews, then the add-on card.');
    self::assertSame('TICKET_TESTING_SIDEBAR', $sources[1]['source']['slot']);

    $zone = $sources[0]['source']['component'];
    self::assertSame('bb_theme:zone', $zone['component_id']);
    self::assertSame('Reviews', $zone['slots']['heading']['sources'][0]['source']['value']);
    self::assertSame('bb_review_write', $zone['slots']['actions']['sources'][0]['source_id']);
    self::assertSame(
      'views_block:ticket_comments-reviews',
      $zone['slots']['content']['sources'][0]['source']['plugin_id'],
    );
  }

  /**
   * The test links sit beside the instruction, atop the sidebar.
   */
  public function testTestLinksSitBesideTheInstructions(): void {
    $root = dirname(DRUPAL_ROOT);
    foreach (['/recipes/bakers/config/', '/config/sync/'] as $home) {
      $view = Yaml::decode((string) file_get_contents($root . $home . 'views.view.ticket_testing.yml'));
      $canvas = $view['display']['testing']['display_options']['display_extenders']['display_builder']['sources'][0];
      $main = $canvas['source']['component']['slots']['main']['sources'];
      self::assertSame(['view_rows'], array_column($main, 'source_id'), $home);
      $inspector = $canvas['source']['component']['slots']['inspector']['sources'];
      self::assertSame(['bb_ticket_test_links', 'bb_route_ticket_view'], array_column($inspector, 'source_id'), $home);

      $sidebar = Yaml::decode((string) file_get_contents($root . $home . 'core.entity_view_display.bb_ticket.bb_ticket.testing_sidebar.yml'));
      self::assertArrayNotHasKey('links', $sidebar['content'], $home);
      self::assertNotContains('field', array_column($sidebar['third_party_settings']['display_builder']['sources'], 'source_id'), $home);
    }
  }

  /**
   * The row ids of the Testing tab.
   *
   * @return list<string>
   *   The listed comment ids.
   */
  private function testingIds(): array {
    return array_values(array_map(static fn ($row): string => (string) $row->_entity->id(), $this->testingView()->result));
  }

  /**
   * Runs the Testing tab display on the ticket's page.
   */
  private function testingView(): ViewExecutable {
    $request = Request::create('/bakers/ticket/' . $this->ticket->id() . '/testing');
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'test.bb_ticket');
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, new Route('/bakers/ticket/{bb_ticket}/testing'));
    $request->attributes->set('bb_ticket', $this->ticket);
    $request->attributes->set('_raw_variables', new InputBag(['bb_ticket' => (string) $this->ticket->id()]));
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);

    $view = Views::getView('ticket_testing');
    self::assertNotNull($view);
    $view->setRequest($request);
    $view->setDisplay('testing');
    $view->setArguments(['bakers', (string) $this->ticket->id()]);
    $view->execute();
    $this->container->get('request_stack')->pop();
    return $view;
  }

  /**
   * Creates a published or unpublished comment of a type on the ticket.
   */
  private function comment(string $type, int $created, int $published = 1): ContentEntityInterface {
    $comment = $this->create('bb_comment', [
      'ticket_id' => $this->ticket->id(),
      'author' => $this->member->id(),
      'body' => ['value' => $type, 'format' => 'bb_rich'],
      'type' => $type,
      'created' => $created,
    ]);
    // A new comment is always published; unpublishing is a later save.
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
