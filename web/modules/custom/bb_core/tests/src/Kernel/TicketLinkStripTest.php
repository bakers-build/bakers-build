<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\ui_patterns\SourcePluginBase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Route;

/**
 * A ticket's links: the strip under its title and the Testing tab's group.
 */
#[Group('bb_core')]
final class TicketLinkStripTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * A test report artifact URL.
   */
  private const REPORT = 'https://gitlab.example.com/g/g/-/jobs/1/artifacts/file/playwright-report/index.html';

  /**
   * A login entry point of the ticket.
   */
  private const ENTRY = 'https://app.example.com/bakers/ticket/bakers-142/link/login?user=north-lead&path=/';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og', 'island', 'link', 'text', 'filter', 'markdown_easy', 'views',
    'ui_patterns', 'bb_core', 'bb_property_access_test',
  ];

  /**
   * The ticket whose links are read.
   */
  private ContentEntityInterface $ticket;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_workspace', 'bb_group', 'bb_team',
      'bb_project', 'bb_ticket', 'bb_thread', 'bb_run', 'bb_comment', 'bb_term',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user']);
    $this->setUpCurrentUser(['uid' => 1], ['administer bakers']);
    $workspace = $this->create('bb_workspace', ['name' => 'bakers.build', 'slug' => 'bakers']);
    $group = $this->create('bb_group', ['name' => 'Group', 'workspace_id' => $workspace->id()]);
    $project = $this->create('bb_project', ['name' => 'Main', 'key' => 'BB', 'group_id' => $group->id()]);
    $this->ticket = $this->create('bb_ticket', [
      'title' => 'Ticket',
      'state' => 'todo',
      'workflow' => 'bb_work',
      'project_id' => $project->id(),
      'origin' => 'https://jira.example.com/browse/X-1',
      'links' => [
        ['uri' => 'https://github.com/o/r/pull/485', 'title' => 'PR #485'],
        ['uri' => 'https://example.com/spec', 'title' => 'Spec'],
        ['uri' => self::REPORT, 'title' => 'Report'],
        ['uri' => 'https://bb-142.ddev.site/board', 'title' => 'Preview'],
        ['uri' => self::ENTRY, 'title' => 'Log in as Northside lead'],
      ],
    ]);
  }

  /**
   * The strip groups Code then Context, each pill a URL, no test links.
   */
  public function testHeaderStripGroupsTicketLinks(): void {
    $build = $this->source('bb_ticket_link_strip', 'entity.bb_ticket.canonical');

    self::assertSame('bb_theme:link-strip', $build['#component']);
    $groups = $build['#props']['groups'];
    self::assertSame(['Code', 'Context'], array_column($groups, 'label'));
    self::assertSame(['https://github.com/o/r/pull/485'], array_column($groups[0]['links'], 'url'));
    self::assertSame(
      ['https://example.com/spec', 'https://jira.example.com/browse/X-1'],
      array_column($groups[1]['links'], 'url'),
    );
    self::assertContains('user', $build['#cache']['contexts']);
  }

  /**
   * Without view access to the links, only the origin is left.
   */
  public function testHiddenLinksLeaveOnlyTheOrigin(): void {
    $this->container->get('state')->set('bb_property_access_test.denied', ['view' => ['links']]);

    $build = $this->source('bb_ticket_link_strip', 'entity.bb_ticket.canonical');
    self::assertSame(['Origin'], array_column($build['#props']['groups'][0]['links'], 'title'));

    $this->container->get('state')->set('bb_property_access_test.denied', ['view' => ['links', 'origin']]);
    self::assertArrayNotHasKey('#component', $this->source('bb_ticket_link_strip', 'entity.bb_ticket.canonical'));
  }

  /**
   * A page that is not a ticket's renders no strip.
   */
  public function testNoStripOffTheTicketPage(): void {
    self::assertArrayNotHasKey('#component', $this->source('bb_ticket_link_strip', 'entity.bb_project.canonical'));
  }

  /**
   * The Testing tab's group holds the report, preview and entry links only.
   */
  public function testTestLinksAreTheReportAndPreview(): void {
    $this->markReadyToTest();
    $build = $this->source('bb_ticket_test_links', 'view.ticket_testing.testing');

    self::assertSame('bb_theme:link-group', $build['#component']);
    self::assertSame('Test links', $build['#props']['label']);
    self::assertSame(
      [self::REPORT, 'https://bb-142.ddev.site/board', self::ENTRY],
      array_column($build['#props']['links'], 'url'),
    );
  }

  /**
   * No test links, or no access to the links, renders no group.
   */
  public function testNoTestLinksNoGroup(): void {
    $this->container->get('state')->set('bb_property_access_test.denied', ['view' => ['links']]);
    self::assertArrayNotHasKey('#component', $this->source('bb_ticket_test_links', 'view.ticket_testing.testing'));

    $this->container->get('state')->set('bb_property_access_test.denied', []);
    $this->ticket->set('links', [['uri' => 'https://github.com/o/r/pull/485', 'title' => 'PR']])->save();
    self::assertArrayNotHasKey('#component', $this->source('bb_ticket_test_links', 'view.ticket_testing.testing'));
  }

  /**
   * Without ready-to-test the group is gone; the links stay on the ticket.
   */
  public function testTestLinksNeedReadyToTest(): void {
    self::assertArrayNotHasKey('#component', $this->source('bb_ticket_test_links', 'view.ticket_testing.testing'));

    $this->markReadyToTest();
    self::assertSame('bb_theme:link-group', $this->source('bb_ticket_test_links', 'view.ticket_testing.testing')['#component']);

    $this->ticket->set('labels', [])->save();
    self::assertArrayNotHasKey('#component', $this->source('bb_ticket_test_links', 'view.ticket_testing.testing'));
    self::assertCount(5, $this->ticket->get('links'), 'The links stay stored.');
  }

  /**
   * Gives the ticket the ready-to-test label.
   */
  private function markReadyToTest(): void {
    $this->ticket->set('labels', [$this->create('bb_term', ['vid' => 'label', 'name' => 'ready-to-test'])->id()])->save();
  }

  /**
   * A source's value on a route that carries the ticket.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function source(string $plugin_id, string $route_name): array {
    $request = Request::create('/');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $request->attributes->add([
      RouteObjectInterface::ROUTE_NAME => $route_name,
      RouteObjectInterface::ROUTE_OBJECT => new Route('/ticket/{bb_ticket}'),
      'bb_ticket' => $this->ticket,
    ]);
    $this->container->get('request_stack')->push($request);
    $this->container->get('current_route_match')->resetRouteMatch();
    $source = $this->container->get('plugin.manager.ui_patterns_source')->createInstance($plugin_id, []);
    self::assertInstanceOf(SourcePluginBase::class, $source);
    $value = $source->getPropValue();
    self::assertIsArray($value);
    return $value;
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

}
