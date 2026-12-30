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
      self::assertContains("$key changed $project", $this->rows());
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
    $comment = $this->comment($ticket);
    $other = $this->otherProject(TRUE);
    $this->forget();
    $ticket->set('project_id', $other->id())->save();
    self::assertContains('bb_ticket:' . $ticket->id() . ' deleted ' . $this->project->id(), $this->rows());
    self::assertContains('bb_ticket:' . $ticket->id() . ' added ' . $other->id(), $this->rows());
    self::assertSame([], preg_grep('/^bb_comment:' . $comment->id() . ' /', $this->rows()));
  }

  /**
   * Only the tags of the four types count, and only of stored entities.
   */
  public function testIgnoresOtherTags(): void {
    $ticket = $this->ticket('CL-4');
    $this->forget();
    $tags = $this->container->get('cache_tags.invalidator');
    $tags->invalidateTags([
      'bb_ticket_list',
      'bb_ticket:x',
      'bb_ticket:999',
      'bb_project:' . $this->project->id(),
      'node:' . $ticket->id(),
      'config:bb_ticket:1',
    ]);
    self::assertSame([], $this->rows());
    $tags->invalidateTags(['bb_ticket:' . $ticket->id()]);
    self::assertSame(['bb_ticket:' . $ticket->id() . ' changed ' . $this->project->id()], $this->rows());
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
