<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\Core\Entity\EntityInterface;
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
   * Replaced comments count neither as newest nor in the facets.
   */
  public function testReplacedCommentsAreLeftOut(): void {
    $ticket = $this->ticket('TR-10');
    $spec = $this->comment($ticket, 'spec', 1000);
    $old = $this->comment($ticket, 'plan', 2000);
    $new = $this->comment($ticket, 'plan', 3000, ['replaces' => $old->id()]);

    $out = $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $ticket->getIdentifier()]));

    self::assertSame([$spec->uuid(), $new->uuid()], array_column($out['comments'], 'id'));
    self::assertArrayNotHasKey('replaces', $out['comments'][0]);
    self::assertSame($old->uuid(), $out['comments'][1]['replaces']);
    self::assertSame([
      'type' => [
        ['value' => 'plan', 'count' => 1, 'newest' => date('c', 3000)],
        ['value' => 'spec', 'count' => 1, 'newest' => date('c', 1000)],
      ],
      'author' => [['value' => 'actor', 'count' => 2, 'newest' => date('c', 3000)]],
    ], $out['comment_facets']);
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
   * An unknown or unreadable ticket is an input error naming it.
   */
  public function testUnreadableTicketFails(): void {
    $id = $this->ticket('TR-2')->getIdentifier();
    $this->assertFailure($this->runTool('bakers_ticket_read', ['ticket' => 'TR-404']), 'TR-404');
    $this->container->get('current_user')->setAccount($this->account('outsider', ['skill_user']));
    $this->assertFailure($this->runTool('bakers_ticket_read', ['ticket' => $id]), $id);
  }

}
