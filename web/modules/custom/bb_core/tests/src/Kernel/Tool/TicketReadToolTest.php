<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\Core\Entity\EntityInterface;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A ticket read through its tool carries its fields and readable comments.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TicketReadToolTest extends BakersToolTestBase {

  use ForeignWorkspaceTrait;

  /**
   * Read exposes canonical location and people without leaking private mail.
   */
  public function testReadReturnsLocationAndPeople(): void {
    $this->container->get('router.builder')->rebuild();
    $other = $this->account('reviewer');
    $other->set('mail', 'private@example.test')->save();
    $ticket = $this->ticket('TR-people', [
      'reviewers' => [$other->id()],
      'assignee_user_id' => $this->actor->id(),
      'origin' => 'legacy origin',
    ]);
    $out = $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $ticket->uuid()]));
    self::assertSame([['uuid' => $other->uuid(), 'name' => 'reviewer', 'mail' => NULL, 'service_account' => FALSE]], $out['reviewers']);
    self::assertSame(['uuid' => $this->actor->uuid(), 'name' => 'actor', 'mail' => NULL, 'service_account' => FALSE], $out['assignee']);
    self::assertSame('legacy origin', $out['origin']);
    self::assertSame($ticket->toUrl()->setAbsolute()->toString(), $out['url']);
    Role::load('skill_user')->grantPermissions(['view user email addresses'])->save();
    $out = $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $ticket->uuid()]));
    self::assertSame('private@example.test', $out['reviewers'][0]['mail']);
  }

  /**
   * Read, list and update preserve field visibility restrictions.
   */
  public function testMetadataFieldAccess(): void {
    $this->enableModules(['bb_property_access_test']);
    $this->container->get('router.builder')->rebuild();
    $ticket = $this->ticket('TR-private', [
      'reviewers' => [$this->actor->id()],
      'assignee_user_id' => $this->actor->id(),
      'origin' => 'private origin',
      'links' => [['uri' => 'https://example.test/private', 'title' => 'Private']],
    ]);
    $this->container->get('state')->set('bb_property_access_test.denied', [
      'view' => ['origin', 'reviewers', 'assignee_user_id', 'links'],
      'edit' => ['reviewers', 'links'],
    ]);
    $read = $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $ticket->uuid()]));
    self::assertNull($read['origin']);
    self::assertSame([], $read['links']);
    self::assertSame([], $read['reviewers']);
    self::assertNull($read['assignee']);
    $list = $this->outputs($this->runTool('bakers_ticket_list', ['project' => $this->project->uuid()]));
    self::assertNull($list['tickets'][0]['origin']);
    self::assertSame([], $list['tickets'][0]['links']);
    $update = $this->outputs($this->runTool('bakers_ticket_update', [
      'ticket' => $ticket->uuid(),
      'title' => 'Visible title',
    ]));
    self::assertSame([], $update['reviewers']);
    self::assertNull($update['assignee']);
    self::assertSame([], $update['links']);
    foreach (['reviewers_remove' => [$this->actor->uuid()], 'links_remove' => ['https://example.test/private']] as $input => $value) {
      $this->assertFailure($this->runTool('bakers_ticket_update', ['ticket' => $ticket->uuid(), $input => $value]), 'You may not change');
    }
  }

  /**
   * Returns the ticket fields and its comments in chronological order.
   */
  public function testReadReturnsFieldsAndComments(): void {
    $ticket = $this->ticket('TR-1', [
      'description' => ['value' => "## Goal\n", 'format' => 'bb_rich'],
      'ticket_type' => $this->term('type', 'feature')->id(),
      'labels' => [$this->term('label', 'retro')->id(), $this->term('label', 'ui')->id()],
      'links' => [['uri' => 'https://example.com/mr/1', 'title' => 'MR']],
    ]);
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_comment');
    $comment = static fn (string $type, string $body, int $created) => $storage->create([
      'ticket_id' => $ticket->id(),
      'type' => $type,
      'body' => ['value' => $body, 'format' => 'bb_rich'],
      'created' => $created,
    ]);
    $second = $comment('plan', 'second', 2000);
    $second->save();
    $first = $comment('spec', 'first', 1000);
    $first->save();

    $out = $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $ticket->getIdentifier()]));

    self::assertSame($ticket->uuid(), $out['id']);
    self::assertSame($ticket->getIdentifier(), $out['identifier']);
    self::assertSame('TR-1', $out['title']);
    self::assertSame('qualification', $out['state']);
    self::assertSame('bb_work', $out['workflow']);
    self::assertSame("## Goal\n", $out['description']);
    self::assertSame('feature', $out['type']);
    self::assertNull($out['recipe'] ?? NULL);
    self::assertSame(['retro', 'ui'], $out['labels']);
    self::assertSame([['uri' => 'https://example.com/mr/1', 'title' => 'MR']], $out['links']);
    self::assertSame([
      ['id' => $first->uuid(), 'type' => 'spec', 'body' => 'first', 'created' => date('c', 1000), 'author' => 'actor'],
      ['id' => $second->uuid(), 'type' => 'plan', 'body' => 'second', 'created' => date('c', 2000), 'author' => 'actor'],
    ], $out['comments']);
  }

  /**
   * By default returns the 2 newest readable comments and facets over all.
   */
  public function testDefaultReturnsTwoNewestCommentsAndFacets(): void {
    $other = $this->account('other', ['skill_user']);
    $ticket = $this->ticket('TR-6', ['reviewers' => [$other->id()]]);
    $spec = $this->comment($ticket, 'spec', 1000);
    $plan = $this->comment($ticket, 'plan', 2000, ['author' => $other->id()]);
    $test = $this->comment($ticket, 'test', 3000);
    // Another author's draft review is unreadable to the actor.
    $this->container->get('entity_type.manager')->getStorage('bb_comment_type')
      ->create(['id' => 'review', 'label' => 'Review'])
      ->save();
    $this->container->get('entity_type.bundle.info')->clearCachedBundles();
    $this->comment($ticket, 'secret', 4000, ['bundle' => 'review', 'author' => $other->id()]);

    $out = $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $ticket->getIdentifier()]));

    self::assertSame([$plan->uuid(), $test->uuid()], array_column($out['comments'], 'id'));
    self::assertSame([
      'type' => [
        ['value' => 'plan', 'count' => 1, 'newest' => date('c', 2000)],
        ['value' => 'spec', 'count' => 1, 'newest' => date('c', 1000)],
        ['value' => 'test', 'count' => 1, 'newest' => date('c', 3000)],
      ],
      'author' => [
        ['value' => 'actor', 'count' => 2, 'newest' => date('c', 3000)],
        ['value' => 'other', 'count' => 1, 'newest' => date('c', 2000)],
      ],
    ], $out['comment_facets']);

    $read = fn (int $newest): array => array_column($this->outputs($this->runTool('bakers_ticket_read', [
      'ticket' => $ticket->getIdentifier(),
      'newest' => $newest,
    ]))['comments'], 'id');
    self::assertSame([], $read(0));
    self::assertSame([$spec->uuid(), $plan->uuid(), $test->uuid()], $read(10));
  }

  /**
   * Types select the newest `newest` readable comments per named type.
   */
  public function testTypesSelectNewestPerType(): void {
    $ticket = $this->ticket('TR-9');
    $qualification = $this->comment($ticket, 'qualification', 1000);
    $this->comment($ticket, 'spec', 1100);
    $plans = [$this->comment($ticket, 'plan', 1200)];
    $newestQualification = $this->comment($ticket, 'qualification', 2000);
    $this->comment($ticket, 'spec', 2100);
    $plans[] = $this->comment($ticket, 'plan', 2200);
    $plans[] = $this->comment($ticket, 'plan', 3200);
    $read = fn (array $values): array => $this->outputs($this->runTool('bakers_ticket_read', [
      'ticket' => $ticket->getIdentifier(),
    ] + $values));
    $ids = static fn (array $out): array => array_column($out['comments'], 'id');
    $facets = $read([])['comment_facets'];

    $out = $read(['types' => ['qualification', 'plan'], 'newest' => 1]);
    self::assertSame([$newestQualification->uuid(), $plans[2]->uuid()], $ids($out));
    self::assertSame($facets, $out['comment_facets']);
    self::assertSame([$plans[2]->uuid()], $ids($read(['types' => ['plan', 'no_such_type'], 'newest' => 1])));
    self::assertSame([$plans[1]->uuid(), $plans[2]->uuid()], $ids($read(['types' => ['plan']])));
    $allPlans = array_map(static fn ($plan): string => $plan->uuid(), $plans);
    self::assertSame($allPlans, $ids($read(['types' => ['plan'], 'newest' => 5])));
    self::assertSame($ids($read([])), $ids($read(['types' => []])));
    $qualifications = [$qualification->uuid(), $newestQualification->uuid()];
    self::assertSame($qualifications, $ids($read(['types' => ['qualification'], 'newest' => 3])));
  }

  /**
   * Never returns a newer comment of a named type the caller cannot view.
   */
  public function testTypesSkipUnreadableComments(): void {
    $other = $this->account('other', ['skill_user']);
    $ticket = $this->ticket('TR-10', ['reviewers' => [$other->id()]]);
    $plan = $this->comment($ticket, 'plan', 1000);
    $this->container->get('entity_type.manager')->getStorage('bb_comment_type')
      ->create(['id' => 'review', 'label' => 'Review'])
      ->save();
    $this->container->get('entity_type.bundle.info')->clearCachedBundles();
    $this->comment($ticket, 'plan', 2000, ['bundle' => 'review', 'author' => $other->id()]);

    $out = $this->outputs($this->runTool('bakers_ticket_read', [
      'ticket' => $ticket->getIdentifier(),
      'types' => ['plan'],
      'newest' => 1,
    ]));
    self::assertSame([$plan->uuid()], array_column($out['comments'], 'id'));
  }

  /**
   * A negative `newest` is an input error.
   */
  public function testNegativeNewestFails(): void {
    $this->assertFailure($this->runTool('bakers_ticket_read', [
      'ticket' => $this->ticket('TR-7')->getIdentifier(),
      'newest' => -1,
    ]), 'newest');
  }

  /**
   * The default read of a ticket shaped like a large real one stays small.
   *
   * Body sizes of a real 60-comment ticket (787,122 characters), oldest first.
   */
  public function testDefaultReadOfLargeTicketFits(): void {
    $sizes = [
      7646, 4386, 2610, 7873, 10355, 5981, 1990, 601, 4682, 7605, 1444, 786, 4461, 1158, 872,
      8495, 30409, 22532, 10143, 17657, 19910, 24633, 16178, 17409, 28494, 30388, 53816, 44188,
      47915, 61982, 20669, 15266, 16589, 30208, 34656, 16389, 15513, 7535, 2184, 5859, 2394,
      35490, 7594, 1801, 3199, 1336, 10947, 2565, 1539, 11968, 3359, 302, 1266, 838, 16467,
      3807, 13600, 4511, 2343, 329,
    ];
    $ticket = $this->ticket('TR-8');
    foreach ($sizes as $i => $size) {
      $body = ['value' => str_repeat('x', $size), 'format' => 'bb_rich'];
      $this->comment($ticket, 'summary', 1000 + $i, ['body' => $body]);
    }
    $out = $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $ticket->getIdentifier()]));
    self::assertCount(2, $out['comments']);
    self::assertLessThanOrEqual(100000, strlen((string) json_encode($out)));
  }

  /**
   * Saves a published comment by the actor on the ticket.
   *
   * @param \Drupal\Core\Entity\EntityInterface $ticket
   *   The ticket.
   * @param string $type
   *   The comment type, also its body.
   * @param int $created
   *   The creation timestamp.
   * @param array<string, mixed> $values
   *   Field values overriding the defaults.
   *   Field values overriding the defaults.
   */
  private function comment(EntityInterface $ticket, string $type, int $created, array $values = []): EntityInterface {
    $comment = $this->container->get('entity_type.manager')->getStorage('bb_comment')->create($values + [
      'ticket_id' => $ticket->id(),
      'type' => $type,
      'body' => ['value' => $type, 'format' => 'bb_rich'],
      'created' => $created,
    ]);
    $comment->save();
    return $comment;
  }

  /**
   * Returns the project, branches, conductor, freeze and metric rows.
   */
  public function testReadReturnsProjectBranchConductorFreezeAndMetrics(): void {
    $conductor = $this->conductor('tr-conductor');
    $ticket = $this->ticket('TR-4', [
      'branch_name' => 'release/2.0',
      'conductor_id' => $conductor->id(),
      'frozen' => TRUE,
      'metrics' => [['name' => 'job_rating.stars', 'value' => '4', 'unit' => NULL]],
    ]);
    $out = $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $ticket->getIdentifier()]));
    self::assertSame($this->project->uuid(), $out['project']);
    self::assertSame('release/2.0', $out['branch_name']);
    self::assertSame('main', $out['base_branch']);
    self::assertSame($conductor->uuid(), $out['conductor']);
    self::assertTrue($out['frozen']);
    self::assertSame([['name' => 'job_rating.stars', 'value' => 4.0, 'unit' => NULL]], $out['metrics']);
  }

  /**
   * A guest reads the ticket but not its conductor, which stays undisclosed.
   */
  public function testUnviewableConductorIsNull(): void {
    $ticket = $this->ticket('TR-5', ['conductor_id' => $this->conductor('tr-hidden')->id()]);
    $guest = $this->account('guest', ['skill_user']);
    $this->addMembership($this->workspace, $guest, ['guest']);
    $this->addMembership($this->project->get('teams')->entity, $guest);
    $this->container->get('current_user')->setAccount($guest);
    $out = $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $ticket->getIdentifier()]));
    self::assertNull($out['conductor']);
  }

  /**
   * Saves an active conductor of the tool project owned by the actor.
   */
  private function conductor(string $id): EntityInterface {
    $conductor = $this->container->get('entity_type.manager')->getStorage('bb_conductor')->create([
      'conductor_id' => $id,
      'label' => $id,
      'owner_user_id' => $this->actor->id(),
      'active' => TRUE,
      'status' => 'online',
      'project_id' => $this->project->id(),
    ]);
    $conductor->save();
    return $conductor;
  }

  /**
   * Lists the viewable deployments carrying the ticket with their environments.
   */
  public function testReadReturnsDeployments(): void {
    $this->installEntitySchema('bb_environment');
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
    $foreign = $this->entity('bb_workspace', [
      'name' => 'foreign',
      'slug' => 'foreign',
      'owner_user_id' => $this->account('stranger')->id(),
    ]);
    $group = $this->entity('bb_group', ['name' => 'foreign-group', 'workspace_id' => $foreign->id()]);
    $project = $this->entity('bb_project', ['name' => 'foreign-project', 'group_id' => $group->id()]);
    $this->ticket('TR-D3', [
      'ticket_type' => $type,
      'referenced_tickets' => [$ticket->id()],
      'project_id' => $project->id(),
    ]);

    self::assertSame([
      ['identifier' => $first->getIdentifier(), 'environments' => ['production']],
      ['identifier' => $second->getIdentifier(), 'environments' => []],
    ], $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $ticket->getIdentifier()]))['deployments']);
    self::assertSame([], $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $unreferenced->getIdentifier()]))['deployments']);
  }

  /**
   * Lists the readable blockers with identifier, title and state.
   */
  public function testReturnsReadableBlockers(): void {
    $open = $this->ticket('TR-B1', ['title' => 'Open blocker']);
    $done = $this->ticket('TR-B2', ['title' => 'Done blocker', 'state' => 'done']);
    $foreign = $this->entity('bb_workspace', [
      'name' => 'foreign',
      'slug' => 'foreign',
      'owner_user_id' => $this->account('stranger')->id(),
    ]);
    $group = $this->entity('bb_group', ['name' => 'foreign-group', 'workspace_id' => $foreign->id()]);
    $project = $this->entity('bb_project', ['name' => 'foreign-project', 'group_id' => $group->id()]);
    $hidden = $this->ticket('TR-B3', ['project_id' => $project->id()]);
    $ticket = $this->ticket('TR-B', ['blocked_by' => [$open->id(), $hidden->id(), $done->id()]]);
    self::assertSame([
      ['identifier' => $open->getIdentifier(), 'title' => 'Open blocker', 'state' => 'qualification'],
      ['identifier' => $done->getIdentifier(), 'title' => 'Done blocker', 'state' => 'done'],
    ], $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $ticket->getIdentifier()]))['blocked_by']);
    self::assertSame([], $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $open->getIdentifier()]))['blocked_by']);
  }

  /**
   * Returns the readable parent, children and the tickets it blocks.
   */
  public function testReturnsParentChildrenAndBlocks(): void {
    $epic = $this->ticket('TR-P', ['title' => 'Epic']);
    $child = $this->ticket('TR-P1', ['title' => 'Child', 'parent_id' => $epic->id()]);
    $foreign = $this->entity('bb_workspace', [
      'name' => 'foreign',
      'slug' => 'foreign',
      'owner_user_id' => $this->account('stranger')->id(),
    ]);
    $group = $this->entity('bb_group', ['name' => 'foreign-group', 'workspace_id' => $foreign->id()]);
    $project = $this->entity('bb_project', ['name' => 'foreign-project', 'group_id' => $group->id()]);
    $this->ticket('TR-P2', ['project_id' => $project->id(), 'parent_id' => $epic->id(), 'blocked_by' => [$epic->id()]]);
    $waiting = $this->ticket('TR-P3', ['title' => 'Waiting', 'blocked_by' => [$epic->id()]]);
    $read = $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $epic->getIdentifier()]));
    self::assertNull($read['parent']);
    self::assertSame([['identifier' => $child->getIdentifier(), 'title' => 'Child', 'state' => 'qualification']], $read['children']);
    self::assertSame([['identifier' => $waiting->getIdentifier(), 'title' => 'Waiting', 'state' => 'qualification']], $read['blocks']);
    $read = $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $child->getIdentifier()]));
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
    self::assertSame(2, $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $medium->uuid()]))['priority']);
    self::assertNull($this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $none->uuid()]))['priority']);
  }

  /**
   * Returns the time estimate in seconds, or null without one.
   */
  public function testReturnsTimeEstimate(): void {
    $set = $this->ticket('TR-estimate', ['time_estimate' => 23400]);
    $none = $this->ticket('TR-no-estimate');
    self::assertSame(23400, $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $set->uuid()]))['time_estimate']);
    self::assertNull($this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $none->uuid()]))['time_estimate']);
  }

  /**
   * An unknown or unreadable ticket is an input error naming it.
   */
  public function testUnreadableTicketFails(): void {
    $id = $this->ticket('TR-2')->getIdentifier();
    $this->assertFailure($this->runTool('bakers_ticket_read', ['ticket' => 'TR-404']), 'TR-404');
    $this->container->get('current_user')->setAccount($this->account('outsider', ['skill_user']));
    $this->assertFailure($this->runTool('bakers_ticket_read', ['ticket' => $id]), $id);
  }

  /**
   * Read shows the times and, for an imported ticket, who imported it when.
   */
  public function testReadShowsTimesAndImport(): void {
    $this->container->get('router.builder')->rebuild();
    $imported = $this->ticket('TR-imported', [
      'created' => 1000000000,
      'changed' => 1000000500,
      'imported_by' => $this->actor->id(),
      'imported_at' => 1700000000,
      'imported_author' => 'Jane Former',
    ]);
    $out = $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $imported->uuid()]));
    self::assertSame(date('c', 1000000000), $out['created']);
    self::assertSame(date('c', 1000000500), $out['changed']);
    self::assertSame($this->actor->uuid(), $out['import']['by']['uuid']);
    self::assertSame(date('c', 1700000000), $out['import']['at']);
    self::assertSame('Jane Former', $out['import']['author']);
    $plain = $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $this->ticket('TR-plain')->uuid()]));
    self::assertNull($plain['import']);
  }

}
