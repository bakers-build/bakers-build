<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\bb_core\Entity\BbCommentInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A comment published through its tool is typed Markdown on the ticket.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class CommentCreateToolTest extends BakersToolTestBase {

  /**
   * Stores the Markdown source as bb_rich with the given type.
   */
  public function testPublishStoresTypedMarkdown(): void {
    $ticket = $this->ticket('TL-1');
    $body = "# Plan\n\n- one `step`\n";
    $out = $this->outputs($this->runTool('bakers_comment_create', [
      'ticket' => $ticket->getIdentifier(),
      'type' => 'plan',
      'body' => $body,
    ]));
    self::assertSame('plan', $out['type']);
    $stored = $this->container->get('entity.repository')->loadEntityByUuid('bb_comment', $out['id']);
    self::assertInstanceOf(BbCommentInterface::class, $stored);
    self::assertSame($body, $stored->get('body')->value);
    self::assertSame('bb_rich', $stored->get('body')->format);
    self::assertSame('plan', $stored->get('type')->value);
    self::assertSame($ticket->id(), $stored->get('ticket_id')->target_id);
    self::assertSame($this->actor->id(), $stored->get('author')->target_id);
  }

  /**
   * Each type accepts its byte limit and refuses the next byte atomically.
   */
  public function testCommentByteBudgets(): void {
    $ticket = $this->ticket('TL-budget');
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_comment');
    $budgets = [
      'qualification' => 4096,
      'test' => 4096,
      'debug_diagnose' => 4096,
      'spec' => 6144,
      'plan' => 6144,
      'coding' => 6144,
      'review' => 6144,
      'acceptance' => 6144,
      'summary' => 6144,
      'retro' => 3072,
      'comment' => 8192,
      'custom' => 8192,
      'description' => 8192,
    ];
    foreach ($budgets as $type => $limit) {
      $body = str_repeat('é', intdiv($limit, 2));
      $values = ['ticket' => $ticket->uuid(), 'type' => $type, 'body' => $body];
      $out = $this->outputs($this->runTool('bakers_comment_create', $values));
      $stored = $this->container->get('entity.repository')->loadEntityByUuid('bb_comment', $out['id']);
      self::assertInstanceOf(BbCommentInterface::class, $stored);
      self::assertSame($body, $stored->get('body')->value);
      $before = $storage->getQuery()->accessCheck(FALSE)->count()->execute();
      $values['body'] .= 'x';
      $this->assertFailure($this->runTool('bakers_comment_create', $values), sprintf('%s is %d UTF-8 bytes; limit %d', $type, $limit + 1, $limit));
      self::assertSame($before, $storage->getQuery()->accessCheck(FALSE)->count()->execute());
    }
  }

  /**
   * The ticket also resolves by UUID.
   */
  public function testTicketByUuid(): void {
    $ticket = $this->ticket('TL-2');
    $out = $this->outputs($this->runTool('bakers_comment_create', [
      'ticket' => $ticket->uuid(),
      'type' => 'comment',
      'body' => 'x',
    ]));
    self::assertSame('comment', $out['type']);
  }

  /**
   * A missing or blank body or an unreadable ticket stores nothing.
   */
  public function testInvalidInputStoresNothing(): void {
    $id = $this->ticket('TL-3')->getIdentifier();
    $this->assertFailure($this->runTool('bakers_comment_create', ['ticket' => $id, 'type' => 'plan']), 'body');
    $blank = ['ticket' => $id, 'type' => 'plan', 'body' => " \t\n\n"];
    $this->assertFailure($this->runTool('bakers_comment_create', $blank), 'body');
    $missing = ['ticket' => 'TL-404', 'type' => 'plan', 'body' => 'x'];
    $this->assertFailure($this->runTool('bakers_comment_create', $missing), 'TL-404');
    $this->container->get('current_user')->setAccount($this->account('outsider', ['skill_user']));
    $this->assertFailure($this->runTool('bakers_comment_create', ['ticket' => $id, 'type' => 'plan', 'body' => 'x']), $id);
    self::assertSame(0, (int) $this->container->get('entity_type.manager')->getStorage('bb_comment')
      ->getQuery()->accessCheck(FALSE)->count()->execute());
  }

  /**
   * One call publishes the new version and marks the named one as replaced.
   */
  public function testReplacesMarksTheOldComment(): void {
    $ticket = $this->ticket('TL-4');
    // Another author's comment, of a type of its own.
    $old = $this->comment($ticket, 'custom', ['author' => $this->account('other', ['skill_user'])->id()]);
    $before = $this->stored($old);

    // An oversize body stores nothing, so the old comment stays current.
    $values = ['ticket' => $ticket->uuid(), 'type' => 'custom', 'replaces' => $old->uuid()];
    $this->assertFailure($this->runTool('bakers_comment_create', $values + ['body' => str_repeat('x', 8193)]), 'limit 8192');
    self::assertSame([(string) $old->uuid()], $this->current($ticket));

    $out = $this->outputs($this->runTool('bakers_comment_create', $values + ['body' => 'new']));
    self::assertSame([$out['id']], $this->current($ticket));
    self::assertSame($before, $this->stored($old), 'Nothing in the old comment changes.');
  }

  /**
   * Without the input, two comments of one type both stay current.
   */
  public function testNothingIsReplacedOnItsOwn(): void {
    $ticket = $this->ticket('TL-5');
    $values = ['ticket' => $ticket->uuid(), 'type' => 'plan', 'body' => 'x'];
    $first = $this->outputs($this->runTool('bakers_comment_create', $values));
    $second = $this->outputs($this->runTool('bakers_comment_create', $values));
    self::assertSame([$first['id'], $second['id']], $this->current($ticket));
  }

  /**
   * A target that cannot be replaced is refused with its reason.
   */
  public function testInvalidTargetsStoreNothing(): void {
    $this->container->get('entity_type.manager')->getStorage('bb_comment_type')
      ->create(['id' => 'review', 'label' => 'Review'])->save();
    $this->container->get('entity_type.bundle.info')->clearCachedBundles();
    $ticket = $this->ticket('TL-6', ['reviewers' => [$this->actor->id()]]);
    $replaced = $this->comment($ticket, 'plan');
    $successor = $this->comment($ticket, 'plan', ['replaces' => $replaced->id()]);
    $hidden = $this->comment($ticket, 'plan', ['author' => $this->account('other', ['skill_user'])->id()]);
    $hidden->set('status', 0)->save();
    $unknown = '00000000-0000-4000-8000-000000000000';
    $cases = [
      [$unknown, $unknown],
      [(string) $hidden->uuid(), (string) $hidden->uuid()],
      [(string) $this->comment($this->ticket('TL-7'), 'plan')->uuid(), 'another ticket'],
      [(string) $this->comment($ticket, 'spec')->uuid(), 'type'],
      [(string) $this->comment($ticket, 'plan', ['bundle' => 'review'])->uuid(), 'review'],
      [(string) $replaced->uuid(), (string) $successor->uuid()],
    ];
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_comment');
    $count = $storage->getQuery()->accessCheck(FALSE)->count()->execute();
    foreach ($cases as [$target, $reason]) {
      $values = ['ticket' => $ticket->uuid(), 'type' => 'plan', 'body' => 'x', 'replaces' => $target];
      $this->assertFailure($this->runTool('bakers_comment_create', $values), $reason);
      self::assertSame($count, $storage->getQuery()->accessCheck(FALSE)->count()->execute());
    }
  }

  /**
   * An edit of either comment keeps the mark valid, also beside a hidden one.
   */
  public function testEditsKeepTheMarkValid(): void {
    $ticket = $this->ticket('TL-8');
    $other = $this->ticket('TL-9');
    foreach (['none', 'old', 'new'] as $hidden) {
      $foreign = ['author' => $this->account("author-$hidden", ['skill_user'])->id()];
      $old = $this->comment($ticket, 'plan', $foreign);
      $new = $this->comment($ticket, 'plan', $foreign + ['replaces' => $old->id()]);
      foreach (['old' => $old, 'new' => $new] as $side => $comment) {
        $comment->set('status', (int) ($side !== $hidden))->save();
        self::assertSame($side !== $hidden, $comment->access('view'));
        $edits = [
          ['body', ['value' => 'edited', 'format' => 'bb_rich'], 0],
          ['type', 'spec', 1],
          ['ticket_id', $other->id(), 1],
        ];
        foreach ($edits as [$field, $value, $violations]) {
          $edited = clone $comment;
          $edited->set($field, $value);
          self::assertCount($violations, $edited->validate()->getEntityViolations(), "hidden: $hidden, edited: $side, field: $field");
        }
      }
    }
  }

  /**
   * Saves a comment on the ticket, by the actor unless told otherwise.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param string $type
   *   The comment type, also its body.
   * @param array<string, mixed> $values
   *   Field values overriding the defaults.
   */
  private function comment(BbTicketInterface $ticket, string $type, array $values = []): BbCommentInterface {
    $comment = $this->container->get('entity_type.manager')->getStorage('bb_comment')->create($values + [
      'ticket_id' => $ticket->id(),
      'type' => $type,
      'body' => ['value' => $type, 'format' => 'bb_rich'],
    ]);
    assert($comment instanceof BbCommentInterface);
    $comment->save();
    return $comment;
  }

  /**
   * The comment's values as stored.
   *
   * @return array<string, mixed>
   *   Values keyed by field name.
   */
  private function stored(BbCommentInterface $comment): array {
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_comment')->loadUnchanged($comment->id());
    assert($stored instanceof BbCommentInterface);
    return $stored->toArray();
  }

  /**
   * The UUIDs of the comments the actor reads as current, oldest first.
   *
   * @return list<string>
   *   Comment UUIDs.
   */
  private function current(BbTicketInterface $ticket): array {
    $out = $this->outputs($this->runTool('bakers_comment_read', ['ticket' => $ticket->uuid()]));
    return array_column($out['comments'], 'id');
  }

}
