<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\bb_core\Entity\BbTerm;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\ui_patterns\SourcePluginBase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Route;

/**
 * A ticket's sub-tickets, or a deployment's tickets, in its main area.
 */
#[Group('bb_core')]
final class TicketChildRowTest extends KernelTestBase {

  use TicketNavigationViewsTrait;
  use UserCreationTrait;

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
   * The project every ticket is in.
   */
  private ContentEntityInterface $project;

  /**
   * The ticket whose page is shown.
   */
  private ContentEntityInterface $ticket;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_workspace', 'bb_group', 'bb_team',
      'bb_project', 'bb_ticket', 'bb_run', 'bb_comment', 'bb_term',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user', 'views']);
    // "Show in list →" links the project tickets page.
    $this->installTicketNavigationViews();
    $this->container->get('router.builder')->rebuild();
    $this->setUpCurrentUser(['uid' => 1], ['administer bakers']);
    $workspace = $this->create('bb_workspace', ['name' => 'bakers.build', 'slug' => 'bakers']);
    $group = $this->create('bb_group', ['name' => 'Group', 'workspace_id' => $workspace->id()]);
    $this->project = $this->create('bb_project', ['name' => 'Main', 'key' => 'BB', 'group_id' => $group->id()]);
    $this->ticket = $this->ticket();
  }

  /**
   * Sub-tickets under their heading, with progress, each in its compact line.
   */
  public function testEpicShowsSubTicketsWithProgress(): void {
    $done = $this->ticket(['parent_id' => $this->ticket->id(), 'state' => 'done']);
    $open = $this->ticket(['parent_id' => $this->ticket->id()]);

    $row = $this->row();
    self::assertSame('bb_theme:zone', $row['#component']);
    self::assertSame('Sub-tickets', $row['#slots']['heading']['#plain_text']);
    self::assertSame('1 of 2 done', $row['#slots']['actions']['#plain_text']);
    self::assertSame([$done->id(), $open->id()], $this->lineIds($row));
    self::assertSame('list_item_compact', $row['#slots']['content'][0]['#view_mode']);
  }

  /**
   * Sub-tickets end with "Show in list →", the parent-filtered list.
   */
  public function testSubTicketsOfferShowInList(): void {
    $this->ticket(['parent_id' => $this->ticket->id()]);

    $content = $this->row()['#slots']['content'];
    $cell = end($content)['#props']['items'][0]['cells']['value'] ?? [];
    self::assertSame('Show in list →', $cell['value'] ?? NULL);
    self::assertInstanceOf(BbTicketInterface::class, $this->ticket);
    self::assertStringContainsString('parent=' . $this->ticket->getIdentifier(), $cell['url'] ?? '');
    self::assertStringContainsString('closed=all', $cell['url'] ?? '');
  }

  /**
   * A deployment lists the tickets it carries instead.
   */
  public function testShipShowsItsTickets(): void {
    $ship = BbTerm::create(['vid' => 'type', 'name' => 'ship']);
    $ship->save();
    $carried = $this->ticket();
    $this->ticket(['parent_id' => $this->ticket->id()]);
    $this->ticket->set('ticket_type', $ship->id())->set('referenced_tickets', [$carried->id()])->save();

    $row = $this->row();
    self::assertSame('Tickets in this deployment', $row['#slots']['heading']['#plain_text']);
    self::assertSame([$carried->id()], $this->lineIds($row));
  }

  /**
   * A sub-ticket the reader may not view is left out, and out of the count.
   */
  public function testUnviewableChildIsLeftOut(): void {
    $hidden = $this->ticket(['parent_id' => $this->ticket->id(), 'state' => 'done']);
    $shown = $this->ticket(['parent_id' => $this->ticket->id()]);
    $this->container->get('state')->set('bb_property_access_test.denied_tickets', [(int) $hidden->id()]);

    $row = $this->row();
    self::assertSame([$shown->id()], $this->lineIds($row));
    self::assertSame('0 of 1 done', $row['#slots']['actions']['#plain_text']);
  }

  /**
   * No sub-ticket is no row at all.
   */
  public function testNoChildrenNoRow(): void {
    self::assertArrayNotHasKey('#component', $this->row());
  }

  /**
   * The row's source value on the ticket's page.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function row(): array {
    $request = Request::create('/');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $request->attributes->add([
      RouteObjectInterface::ROUTE_NAME => 'entity.bb_ticket.canonical',
      RouteObjectInterface::ROUTE_OBJECT => new Route('/ticket/{bb_ticket}'),
      'bb_ticket' => $this->container->get('entity_type.manager')->getStorage('bb_ticket')->loadUnchanged($this->ticket->id()),
    ]);
    $this->container->get('request_stack')->push($request);
    $this->container->get('current_route_match')->resetRouteMatch();
    $source = $this->container->get('plugin.manager.ui_patterns_source')->createInstance('bb_ticket_child_tickets', []);
    self::assertInstanceOf(SourcePluginBase::class, $source);
    $value = $source->getPropValue();
    self::assertIsArray($value);
    return $value;
  }

  /**
   * The ids of the tickets the row's lines render.
   *
   * @param array<string, mixed> $row
   *   The row.
   *
   * @return list<int|string>
   *   The ids, in order.
   */
  private function lineIds(array $row): array {
    return array_values(array_map(
      static fn(array $line): int|string => $line['#bb_ticket']->id(),
      array_filter($row['#slots']['content'], static fn(array $line): bool => isset($line['#bb_ticket'])),
    ));
  }

  /**
   * Creates a ticket in the project.
   *
   * @param array<string, mixed> $values
   *   Values over the defaults.
   */
  private function ticket(array $values = []): ContentEntityInterface {
    return $this->create('bb_ticket', $values + [
      'title' => 'Ticket',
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
   *   The values.
   */
  private function create(string $entity_type_id, array $values): ContentEntityInterface {
    $entity = $this->container->get('entity_type.manager')->getStorage($entity_type_id)->create($values);
    self::assertInstanceOf(ContentEntityInterface::class, $entity);
    $entity->save();
    return $entity;
  }

}
