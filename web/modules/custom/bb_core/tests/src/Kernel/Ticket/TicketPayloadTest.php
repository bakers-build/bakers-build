<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Ticket;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Ticket\TicketPayload;
use Drupal\Core\Database\Database;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Tests\bb_core\Kernel\Tool\BakersToolTestBase;
use Drupal\Tests\bb_core\Kernel\Tool\ForeignWorkspaceTrait;
use Drupal\user\Entity\Role;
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
   * Mail access is asked for the viewer.
   */
  public function testMailAccessFollowsTheViewer(): void {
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
  }

  /**
   * A denied field is left out of both profiles; every other value stays.
   *
   * @param string $field
   *   The denied field, on every ticket.
   * @param array<string, mixed> $expected
   *   The outputs of the full profile it changes.
   * @param array<string, mixed> $summary
   *   The outputs of the summary it changes.
   */
  #[DataProvider('providerDeniedFields')]
  public function testDeniedFieldIsLeftOut(string $field, array $expected, array $summary): void {
    $this->enableModules(['bb_property_access_test']);
    Role::load('skill_user')->grantPermissions(['view bb_environment'])->save();
    $ticket = $this->filled();
    $full = $this->payload()->project($ticket, $this->actor);
    $row = $this->payload()->project($ticket, $this->actor, 'summary');
    foreach ([[$full, $expected], [$row, $summary]] as [$values, $changes]) {
      foreach (array_keys($changes) as $name) {
        self::assertNotEmpty($values[$name], "$name has a value to deny.");
      }
    }

    $this->container->get('state')->set('bb_property_access_test.denied', ['view' => [$field]]);
    self::assertSame(self::changed($full, $expected), $this->payload()->project($ticket, $this->actor));
    self::assertSame(self::changed($row, $summary), $this->payload()->project($ticket, $this->actor, 'summary'));
  }

  /**
   * Replaces outputs; an array of string keys changes each related ticket.
   *
   * @param array<string, mixed> $values
   *   A projection.
   * @param array<string, mixed> $changes
   *   The new values by output name.
   *
   * @return array<string, mixed>
   *   The changed projection.
   */
  private static function changed(array $values, array $changes): array {
    foreach ($changes as $name => $change) {
      if (!is_array($change) || $change === []) {
        $values[$name] = $change;
        continue;
      }
      $values[$name] = array_is_list($values[$name])
        ? array_map(static fn (array $row): array => array_replace($row, $change), $values[$name])
        : array_replace($values[$name], $change);
    }
    return $values;
  }

  /**
   * Every projected field and what its denial changes.
   *
   * @return array<string, array{string, array<string, mixed>, array<string, mixed>}>
   *   Field, changed full outputs and changed summary outputs.
   */
  public static function providerDeniedFields(): array {
    $related = static fn (string $name): array => array_fill_keys(['parent', 'blocked_by', 'children', 'blocks'], [$name => NULL]);
    $cases = [
      'uuid' => [['id' => NULL], ['id' => NULL, 'parent' => NULL]],
      'identifier' => [
        ['identifier' => NULL, 'referenced_tickets' => [], 'deployments' => ['identifier' => NULL]] + $related('identifier'),
        ['identifier' => NULL],
      ],
      'title' => [['title' => NULL] + $related('title'), ['title' => NULL]],
      'state' => [['state' => NULL] + $related('state'), ['state' => NULL]],
      'origin' => [['origin' => NULL], ['origin' => NULL]],
      'links' => [['links' => []], ['links' => []]],
      'labels' => [['labels' => []], ['labels' => []]],
      'frozen' => [['frozen' => NULL], ['frozen' => NULL]],
      'frozen_at' => [[], ['frozen_at' => NULL]],
      'closed' => [[], ['closed' => NULL]],
      'changed' => [['changed' => NULL], ['changed' => NULL]],
      'ticket_type' => [['type' => NULL], ['ticket_type' => NULL]],
      'parent_id' => [['parent' => NULL], ['parent' => NULL]],
      'reviewers' => [['reviewers' => []], []],
      'assignee_user_id' => [['assignee' => NULL], []],
      'number' => [['number' => NULL], []],
      'created' => [['created' => NULL], []],
      'imported_at' => [['import' => NULL], []],
      'imported_by' => [['import' => ['by' => NULL]], []],
      'imported_author' => [['import' => ['author' => NULL]], []],
      'workflow' => [['workflow' => NULL], []],
      'description' => [['description' => NULL], []],
      'recipe' => [['recipe' => NULL], []],
      'project_id' => [['project' => NULL], []],
      'branch_name' => [['branch_name' => NULL], []],
      'base_branch' => [['base_branch' => NULL], []],
      'target_branch' => [['target_branch' => NULL], []],
      'conductor_id' => [['conductor' => NULL], []],
      'priority' => [['priority' => NULL], []],
      'time_estimate' => [['time_estimate' => NULL], []],
      'environments' => [['environments' => [], 'deployments' => ['environments' => []]], []],
      'referenced_tickets' => [['referenced_tickets' => []], []],
      'metrics' => [['metrics' => NULL], []],
      'blocked_by' => [['blocked_by' => [], 'blocks' => []], []],
      'sub_tickets' => [['children' => []], []],
      'deployments' => [['deployments' => []], []],
      'milestone_id' => [['milestone' => NULL], []],
    ];
    $rows = [];
    foreach ($cases as $field => [$full, $summary]) {
      $rows[$field] = [$field, $full, $summary];
    }
    return $rows;
  }

  /**
   * A closed ticket with a value in every projected field.
   */
  private function filled(): BbTicketInterface {
    $this->project->set('key', 'K')->save();
    $production = $this->entity('bb_environment', ['name' => 'production', 'project_id' => $this->project->id()])->id();
    $this->installEntitySchema('bb_milestone');
    $near = [$this->ticket('blocker-near')->id()];
    $ticket = $this->ticket('Filled', [
      'milestone_id' => $this->entity('bb_milestone', ['name' => 'Launch', 'project_id' => $this->project->id()])->id(),
      'description' => ['value' => 'Goal', 'format' => 'bb_rich'],
      'ticket_type' => $this->term('type', 'feature')->id(),
      'recipe' => $this->term('recipe', 'matt')->id(),
      'labels' => [$this->term('label', 'ui')->id()],
      'links' => [['uri' => 'https://example.test/mr/1', 'title' => 'MR']],
      'origin' => 'https://issues.test/1',
      'imported_by' => $this->actor->id(),
      'imported_at' => 1700000000,
      'imported_author' => 'Jane Former',
      'conductor_id' => $this->conductor->id(),
      'assignee_user_id' => $this->actor->id(),
      'reviewers' => [$this->actor->id()],
      'priority' => 2,
      'time_estimate' => 3600,
      'frozen' => TRUE,
      'closed' => TRUE,
      'metrics' => [['name' => 'stars', 'value' => '4', 'unit' => NULL]],
      'environments' => [$production],
      'referenced_tickets' => $near,
      'blocked_by' => $near,
      'parent_id' => $this->ticket('parent-near')->id(),
    ]);
    $this->ticket('child-near', ['parent_id' => $ticket->id()]);
    $this->ticket('waiting-near', ['blocked_by' => [$ticket->id()]]);
    $this->ticket('ship-near', [
      'ticket_type' => $this->term('type', 'ship')->id(),
      'referenced_tickets' => [$ticket->id()],
      'environments' => [$production],
    ]);
    return $this->reload($ticket);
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

  /**
   * The projection has the location and people without leaking private mail.
   */
  public function testReturnsLocationAndPeople(): void {
    $other = $this->account('reviewer');
    $other->set('mail', 'private@example.test')->save();
    $ticket = $this->ticket('TR-people', [
      'reviewers' => [$other->id()],
      'assignee_user_id' => $this->actor->id(),
      'origin' => 'legacy origin',
    ]);
    $out = $this->read($ticket);
    self::assertSame([['uuid' => $other->uuid(), 'name' => 'reviewer', 'mail' => NULL, 'service_account' => FALSE]], $out['reviewers']);
    self::assertSame(['uuid' => $this->actor->uuid(), 'name' => 'actor', 'mail' => NULL, 'service_account' => FALSE], $out['assignee']);
    self::assertSame('legacy origin', $out['origin']);
    self::assertSame($ticket->toUrl()->setAbsolute()->toString(), $out['url']);
    Role::load('skill_user')->grantPermissions(['view user email addresses'])->save();
    $out = $this->read($ticket);
    self::assertSame('private@example.test', $out['reviewers'][0]['mail']);
  }

  /**
   * Lists the viewable deployments of the ticket with their environments.
   */
  public function testReturnsDeployments(): void {
    Role::load('skill_user')->grantPermissions(['view bb_environment'])->save();
    $production = $this->entity('bb_environment', ['name' => 'production', 'project_id' => $this->project->id()]);
    $type = $this->term('type', 'ship')->id();
    $ticket = $this->ticket('TR-T');
    $unreferenced = $this->ticket('TR-U');
    $first = $this->ticket('TR-D1', [
      'ticket_type' => $type,
      'referenced_tickets' => [$ticket->id()],
      'environments' => [$production->id()],
    ]);
    $second = $this->ticket('TR-D2', ['ticket_type' => $type, 'referenced_tickets' => [$ticket->id()]]);
    // A deployment in a workspace the actor does not belong to stays hidden.
    $this->ticket('TR-D3', [
      'ticket_type' => $type,
      'referenced_tickets' => [$ticket->id()],
      'project_id' => $this->foreignProject->id(),
    ]);

    self::assertSame([
      ['identifier' => $first->getIdentifier(), 'environments' => ['production']],
      ['identifier' => $second->getIdentifier(), 'environments' => []],
    ], $this->read($ticket)['deployments']);
    self::assertSame([], $this->read($unreferenced)['deployments']);
  }

  /**
   * Lists the readable blockers with identifier, title and state.
   */
  public function testReturnsReadableBlockers(): void {
    $open = $this->ticket('TR-B1', ['title' => 'Open blocker']);
    $done = $this->ticket('TR-B2', ['title' => 'Done blocker', 'state' => 'done']);
    $hidden = $this->ticket('TR-B3', ['project_id' => $this->foreignProject->id()]);
    $ticket = $this->ticket('TR-B', ['blocked_by' => [$open->id(), $hidden->id(), $done->id()]]);
    self::assertSame([
      ['identifier' => $open->getIdentifier(), 'title' => 'Open blocker', 'state' => 'qualification'],
      ['identifier' => $done->getIdentifier(), 'title' => 'Done blocker', 'state' => 'done'],
    ], $this->read($ticket)['blocked_by']);
    self::assertSame([], $this->read($open)['blocked_by']);
  }

  /**
   * Returns the readable parent, children and the tickets it blocks.
   */
  public function testReturnsParentChildrenAndBlocks(): void {
    $epic = $this->ticket('TR-P', ['title' => 'Epic']);
    $child = $this->ticket('TR-P1', ['title' => 'Child', 'parent_id' => $epic->id()]);
    $this->ticket('TR-P2', [
      'project_id' => $this->foreignProject->id(),
      'parent_id' => $epic->id(),
      'blocked_by' => [$epic->id()],
    ]);
    $waiting = $this->ticket('TR-P3', ['title' => 'Waiting', 'blocked_by' => [$epic->id()]]);
    $read = $this->read($epic);
    self::assertNull($read['parent']);
    self::assertSame([['identifier' => $child->getIdentifier(), 'title' => 'Child', 'state' => 'qualification']], $read['children']);
    self::assertSame([['identifier' => $waiting->getIdentifier(), 'title' => 'Waiting', 'state' => 'qualification']], $read['blocks']);
    $read = $this->read($child);
    self::assertSame(['identifier' => $epic->getIdentifier(), 'title' => 'Epic', 'state' => 'qualification'], $read['parent']);
    self::assertSame([], $read['children']);
    self::assertSame([], $read['blocks']);
  }

  /**
   * Returns the priority, 1 High to 3 Low, or null without one.
   */
  public function testReturnsPriority(): void {
    $medium = $this->ticket('TR-medium', ['priority' => 2]);
    $none = $this->ticket('TR-none');
    self::assertSame(2, $this->read($medium)['priority']);
    self::assertNull($this->read($none)['priority']);
  }

  /**
   * Returns the time estimate in seconds, or null without one.
   */
  public function testReturnsTimeEstimate(): void {
    $set = $this->ticket('TR-estimate', ['time_estimate' => 23400]);
    $none = $this->ticket('TR-no-estimate');
    self::assertSame(23400, $this->read($set)['time_estimate']);
    self::assertNull($this->read($none)['time_estimate']);
  }

  /**
   * The projection has the times and who imported the ticket when.
   */
  public function testShowsTimesAndImport(): void {
    $imported = $this->ticket('TR-imported', [
      'created' => 1000000000,
      'changed' => 1000000500,
      'imported_by' => $this->actor->id(),
      'imported_at' => 1700000000,
      'imported_author' => 'Jane Former',
    ]);
    $out = $this->read($imported);
    self::assertSame(date('c', 1000000000), $out['created']);
    self::assertSame(date('c', 1000000500), $out['changed']);
    self::assertSame($this->actor->uuid(), $out['import']['by']['uuid']);
    self::assertSame(date('c', 1700000000), $out['import']['at']);
    self::assertSame('Jane Former', $out['import']['author']);
    $plain = $this->read($this->ticket('TR-plain'));
    self::assertNull($plain['import']);
  }

  /**
   * The stored ticket as the acting account sees it.
   *
   * @return array<string, mixed>
   *   The full projection.
   */
  private function read(BbTicketInterface $ticket): array {
    return $this->payload()->project($this->reload($ticket), $this->actor);
  }

}
