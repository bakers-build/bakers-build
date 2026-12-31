<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_change_log\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * What the log stores when a ticket, run, thread or comment is written.
 */
#[Group('bb_change_log')]
#[RunTestsInSeparateProcesses]
final class ChangeLogRecordTest extends ChangeLogTestBase {

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = ['bb_activity'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_activity');
    $this->installEntitySchema('bb_notification_setting');
  }

  /**
   * Adding, changing and deleting each of the four types is stored.
   */
  public function testStoresEveryWriteOfTheFourTypes(): void {
    $project = $this->project->id();
    $ticket = $this->ticket('CL-1');
    foreach ([
      fn () => $ticket,
      fn () => $this->comment($ticket),
      fn () => $this->runOf($ticket),
      fn () => $this->thread(),
    ] as $create) {
      $entity = $create();
      $key = $entity->getEntityTypeId() . ':' . $entity->id();
      self::assertContains("$key added $project", $this->rows());
      $this->forget();
      $entity->save();
      self::assertSame(["$key changed $project"], $this->rows());
    }
    foreach ([
      $this->comment($ticket),
      $this->runOf($ticket),
      $this->runOf(NULL, $this->thread()),
      $this->thread(),
      $ticket,
    ] as $entity) {
      $this->forget();
      $key = $entity->getEntityTypeId() . ':' . $entity->id();
      $entity->delete();
      // What goes with a ticket still changes it before it is deleted.
      $own = preg_grep("/^$key /", $this->rows()) ?: [];
      self::assertSame("$key deleted $project", end($own));
      self::assertSame($entity->uuid(), $this->container->get('database')->select('bb_change_log', 'l')->fields('l', ['uuid'])
        ->condition('operation', 'deleted')->condition('entity_type', $entity->getEntityTypeId())->execute()->fetchField());
    }
    $workspaces = $this->container->get('database')->select('bb_change_log', 'l')->distinct()->fields('l', ['workspace_id'])->execute()->fetchCol();
    self::assertEquals([$this->workspace->id()], $workspaces);
  }

  /**
   * What goes with a ticket is deleted too; its thread stays and has changed.
   */
  public function testStoresWhatIsDeletedWithTheTicket(): void {
    $project = $this->project->id();
    $ticket = $this->ticket('CL-2');
    $gone = [$this->comment($ticket), $this->runOf($ticket), $ticket];
    $thread = $this->thread($ticket);
    $this->forget();
    $ticket->delete();
    foreach ($gone as $entity) {
      self::assertContains($entity->getEntityTypeId() . ':' . $entity->id() . " deleted $project", $this->rows());
    }
    self::assertContains('bb_thread:' . $thread->id() . " changed $project", $this->rows());
  }

  /**
   * A moved ticket leaves one project and appears in the other.
   */
  public function testStoresTheMoveOfTickets(): void {
    $ticket = $this->ticket('CL-3');
    $this->comment($ticket);
    $other = $this->otherProject(TRUE);
    $this->forget();
    $ticket->set('project_id', $other->id())->save();
    self::assertSame([
      'bb_ticket:' . $ticket->id() . ' deleted ' . $this->project->id(),
      'bb_ticket:' . $ticket->id() . ' added ' . $other->id(),
    ], $this->rows(), 'Neither a change nor its comment.');
  }

  /**
   * A cache tag belongs to caching and says nothing about a write.
   */
  public function testIgnoresCacheTags(): void {
    $ticket = $this->ticket('CL-4');
    $this->forget();
    $this->container->get('cache_tags.invalidator')->invalidateTags($ticket->getCacheTagsToInvalidate());
    self::assertSame([], $this->rows());
  }

  /**
   * A reported change counts only for stored entities of the four types.
   */
  public function testReportsOnlyStoredEntitiesOfTheFourTypes(): void {
    $ticket = $this->ticket('CL-8');
    $this->forget();
    $this->log()->changed('bb_project', [(int) $this->project->id()]);
    $this->log()->changed('bb_ticket', []);
    $this->log()->changed('bb_ticket', [999, (int) $ticket->id()]);
    self::assertSame(['bb_ticket:' . $ticket->id() . ' changed ' . $this->project->id()], $this->rows());
  }

  /**
   * A new comment or run is told by itself, not as a change of its ticket.
   */
  public function testCommentAndRunLeaveTheirTicketAlone(): void {
    $ticket = $this->ticket('CL-9');
    $project = $this->project->id();
    $this->forget();
    $comment = $this->comment($ticket);
    $run = $this->runOf($ticket);
    self::assertSame([
      'bb_comment:' . $comment->id() . " added $project",
      'bb_run:' . $run->id() . " added $project",
    ], $this->rows());
  }

  /**
   * That a private review existed is not told by its deletion.
   */
  public function testKeepsQuietAboutDeletedPrivateReviews(): void {
    $ticket = $this->ticket('CL-5');
    $review = $this->review($ticket);
    $this->forget();
    $review->delete();
    self::assertSame([], preg_grep('/^bb_comment:/', $this->rows()));
  }

  /**
   * An entry is part of the write: open with it, gone with its rollback.
   */
  public function testRolledBackWriteLeavesNoEntry(): void {
    $ticket = $this->ticket('CL-6');
    $this->forget();
    $transaction = $this->container->get('database')->startTransaction();
    $ticket->set('title', 'other')->save();
    $this->comment($ticket);
    self::assertNotSame([], $this->rows(), 'The entries are written before the commit.');
    $transaction->rollBack();
    unset($transaction);
    self::assertSame([], $this->rows());
  }

  /**
   * An edit is logged, but adds nothing to the activity feed.
   */
  public function testAddsNothingToTheActivityFeed(): void {
    $ticket = $this->ticket('CL-7');
    $activities = fn (): int => (int) $this->container->get('entity_type.manager')->getStorage('bb_activity')->getQuery()->accessCheck(FALSE)->count()->execute();
    $before = $activities();
    $this->forget();
    $ticket->set('title', 'other')->save();
    self::assertNotSame([], $this->rows());
    self::assertSame($before, $activities());
  }

}
