<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Ticket;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Ticket\TicketPayload;
use Drupal\Core\Database\Database;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Tests\bb_core\Kernel\Tool\BakersToolTestBase;
use Drupal\Tests\bb_core\Kernel\Tool\ForeignWorkspaceTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The ticket projection shows each viewer only what that viewer may see.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TicketPayloadTest extends BakersToolTestBase {

  use ForeignWorkspaceTrait;

  /**
   * The conductor of the projected ticket.
   */
  private ContentEntityInterface $conductor;

  /**
   * A project of another workspace, which only `foreign` reads.
   */
  private ContentEntityInterface $foreignProject;

  /**
   * The viewers by name.
   *
   * @var array<string, \Drupal\user\UserInterface>
   */
  private array $viewers;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_environment');
    $this->container->get('router.builder')->rebuild();
    // Rights from the workspace rank alone, as on a real site.
    foreach (['owner' => 'lead', 'member' => 'contributor', 'guest' => 'guest'] as $name => $rank) {
      $this->viewers[$name] = $this->account($name);
      $this->viewers[$name]->set('mail', "$name@example.test")->save();
      $this->addMembership($this->workspace, $this->viewers[$name], [$rank]);
      $this->addMembership($this->project->get('teams')->entity, $this->viewers[$name]);
    }
    [$workspace, $this->viewers['foreign']] = $this->foreignWorkspace();
    $group = $this->entity('bb_group', ['name' => 'foreign-group', 'workspace_id' => $workspace->id()]);
    $this->foreignProject = $this->entity('bb_project', ['name' => 'foreign-project', 'group_id' => $group->id()]);
    $this->seatOnProjectTeam($this->foreignProject, $this->viewers['foreign']);
    $this->container->get('current_user')->setAccount($this->actor);
    $this->conductor = $this->entity('bb_conductor', [
      'conductor_id' => 'runner',
      'label' => 'runner',
      'owner_user_id' => $this->actor->id(),
      'active' => TRUE,
      'status' => 'online',
      'project_id' => $this->project->id(),
    ]);
  }

  /**
   * The service under test.
   */
  private function payload(): TicketPayload {
    return $this->container->get('bb_core.ticket_payload');
  }

  /**
   * A ticket related to one `near` and one `far` ticket in every direction.
   *
   * @param array<string, mixed> $values
   *   Extra field values.
   */
  private function related(array $values = []): BbTicketInterface {
    $far = ['project_id' => $this->foreignProject->id()];
    $both = [$this->ticket('blocker-near')->id(), $this->ticket('blocker-far', $far)->id()];
    $ticket = $this->ticket('Projected', $values + [
      'parent_id' => $this->ticket('parent-near')->id(),
      'blocked_by' => $both,
      'referenced_tickets' => $both,
      'conductor_id' => $this->conductor->id(),
      'assignee_user_id' => $this->viewers['member']->id(),
      'reviewers' => [$this->viewers['owner']->id()],
      'links' => [['uri' => 'https://example.test/mr/1', 'title' => 'MR']],
    ]);
    $ship = $this->term('type', 'ship')->id();
    foreach (['near' => [], 'far' => $far] as $side => $project) {
      $this->ticket("child-$side", $project + ['parent_id' => $ticket->id()]);
      $this->ticket("waiting-$side", $project + ['blocked_by' => [$ticket->id()]]);
      $this->ticket("ship-$side", $project + ['ticket_type' => $ship, 'referenced_tickets' => [$ticket->id()]]);
    }
    return $this->reload($ticket);
  }

  /**
   * The titles behind ticket identifiers.
   *
   * @param array<string> $identifiers
   *   Ticket identifiers.
   *
   * @return array<string>
   *   Their titles, in the same order.
   */
  private function titles(array $identifiers): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_ticket');
    return array_map(static function (string $identifier) use ($storage): string {
      $found = current($storage->loadByProperties(['identifier' => $identifier]));
      self::assertInstanceOf(BbTicketInterface::class, $found);
      return $found->getTitle();
    }, $identifiers);
  }

  /**
   * Relations name only tickets the viewer reads, whoever is logged in.
   */
  #[DataProvider('providerViewers')]
  public function testFullProfilePerViewer(string $viewer, string $current, string $side, bool $conductor): void {
    $ticket = $this->related();
    $this->container->get('current_user')->setAccount($this->viewers[$current]);
    $out = $this->payload()->project($ticket, $this->viewers[$viewer]);
    self::assertSame('Projected', $out['title']);
    self::assertSame($conductor ? $this->conductor->uuid() : NULL, $out['conductor']);
    self::assertSame($side === 'near' ? 'parent-near' : NULL, $out['parent']['title'] ?? NULL);
    self::assertSame(["blocker-$side"], array_column($out['blocked_by'], 'title'));
    self::assertSame(["blocker-$side"], $this->titles($out['referenced_tickets']));
    self::assertSame(["child-$side"], array_column($out['children'], 'title'));
    self::assertSame(["waiting-$side"], array_column($out['blocks'], 'title'));
    self::assertSame(["ship-$side"], $this->titles(array_column($out['deployments'], 'identifier')));
    self::assertSame((int) $this->viewers[$current]->id(), (int) $this->container->get('current_user')->id(), 'The caller is current again.');
  }

  /**
   * Viewers, each also while another user is logged in.
   *
   * @return array<string, array{string, string, string, bool}>
   *   Viewer, current user, the side the viewer reads, conductor visibility.
   */
  public static function providerViewers(): array {
    return [
      'owner' => ['owner', 'owner', 'near', TRUE],
      'owner while a foreign user is current' => ['owner', 'foreign', 'near', TRUE],
      'project member' => ['member', 'member', 'near', TRUE],
      'project member while a foreign user is current' => ['member', 'foreign', 'near', TRUE],
      'guest while the owner is current' => ['guest', 'owner', 'near', FALSE],
      'foreign user' => ['foreign', 'foreign', 'far', FALSE],
      'foreign user while the owner is current' => ['foreign', 'owner', 'far', FALSE],
    ];
  }

  /**
   * One ticket object projected twice keeps nothing of its first viewer.
   */
  public function testSecondViewerOfTheSameObject(): void {
    $ticket = $this->related();
    foreach (['owner' => 'ship-near', 'foreign' => 'ship-far'] as $viewer => $ship) {
      $out = $this->payload()->project($ticket, $this->viewers[$viewer]);
      self::assertSame([$ship], $this->titles(array_column($out['deployments'], 'identifier')), $viewer);
    }
  }

  /**
   * The summary names the parent's UUID only to a viewer who reads it.
   */
  #[DataProvider('providerViewers')]
  public function testSummaryProfilePerViewer(string $viewer, string $current, string $side): void {
    $ticket = $this->related();
    $this->container->get('current_user')->setAccount($this->viewers[$current]);
    $out = $this->payload()->project($ticket, $this->viewers[$viewer], 'summary');
    self::assertSame($ticket->uuid(), $out['id']);
    self::assertSame($side === 'near' ? $ticket->get('parent_id')->entity->uuid() : NULL, $out['parent']);
    self::assertArrayNotHasKey('conductor', $out);
  }

  /**
   * Field and mail access are asked for the viewer.
   */
  public function testFieldAccessFollowsTheViewer(): void {
    $this->enableModules(['bb_property_access_test']);
    $ticket = $this->related([
      'origin' => 'private origin',
      'metrics' => [['name' => 'stars', 'value' => '4', 'unit' => NULL]],
    ]);
    $member = $this->viewers['member'];
    $person = static fn (UserInterface $account, ?string $mail): array => [
      'uuid' => $account->uuid(),
      'name' => $account->getDisplayName(),
      'mail' => $mail,
      'service_account' => FALSE,
    ];
    $out = $this->payload()->project($ticket, $member);
    self::assertSame([$person($this->viewers['owner'], NULL)], $out['reviewers']);
    self::assertSame($person($member, 'member@example.test'), $out['assignee'], 'An account sees its own mail.');
    self::assertSame('private origin', $out['origin']);
    self::assertSame([['name' => 'stars', 'value' => 4.0, 'unit' => NULL]], $out['metrics']);

    $this->container->get('state')->set('bb_property_access_test.denied', [
      'view' => ['origin', 'reviewers', 'assignee_user_id', 'links', 'metrics', 'blocked_by'],
    ]);
    $out = $this->payload()->project($ticket, $member);
    foreach (['origin', 'assignee', 'metrics'] as $field) {
      self::assertNull($out[$field], $field);
    }
    foreach (['reviewers', 'links', 'blocked_by'] as $field) {
      self::assertSame([], $out[$field], $field);
    }
    $row = $this->payload()->project($ticket, $member, 'summary');
    self::assertNull($row['origin']);
    self::assertSame([], $row['links']);
  }

  /**
   * An unknown profile is refused.
   */
  public function testUnknownProfileIsRefused(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->payload()->project($this->ticket('Any'), $this->viewers['owner'], 'compact');
  }

  /**
   * A page costs the same queries however many different parents it has.
   */
  public function testParentsAreLoadedOncePerPage(): void {
    $parents = array_map(fn (int $n) => $this->ticket("Parent $n")->id(), range(1, 6));
    $one = array_map(fn (int $n) => $this->ticket("One $n", ['parent_id' => $parents[0]])->id(), range(1, 6));
    $many = array_map(fn (int $n) => $this->ticket("Many $n", ['parent_id' => $parents[$n - 1]])->id(), range(1, 6));
    // The first run warms scopes and access, so only the page is counted.
    $this->countQueries($one);
    self::assertSame($this->countQueries($one), $this->countQueries($many));
  }

  /**
   * How many queries the summaries of these tickets take.
   *
   * @param array<int|string|null> $ids
   *   Ticket ids, each with a readable parent.
   */
  private function countQueries(array $ids): int {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_ticket');
    $storage->resetCache();
    $page = array_filter($storage->loadMultiple($ids), static fn ($ticket): bool => $ticket instanceof BbTicketInterface);
    Database::startLog('payload');
    $rows = $this->payload()->projectMultiple($page, $this->viewers['member'], 'summary');
    $count = count(Database::getLog('payload'));
    self::assertCount(count($ids), array_filter(array_column($rows, 'parent')));
    return $count;
  }

}
