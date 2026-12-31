<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_change_log\Kernel;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Tests\bb_core\Kernel\ReviewStateTrait;
use Drupal\bb_core\Account\UnknownUser;
use Drupal\bb_core\Entity\BbCommentInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * What a client is told has happened since its last number.
 */
#[Group('bb_change_log')]
#[RunTestsInSeparateProcesses]
final class ChangeLogSinceTest extends ChangeLogTestBase {

  use ReviewStateTrait;

  /**
   * The number a client holds that has seen everything so far.
   */
  private function current(): int {
    return $this->log()->since(NULL, $this->actor, 1)['last'];
  }

  /**
   * Small pages together tell the same as one big answer.
   */
  public function testPagesHaveNoGaps(): void {
    $start = $this->current();
    $expected = [];
    foreach (range(1, 5) as $i) {
      $ticket = $this->ticket("S-$i");
      $expected[] = $ticket->uuid();
      $expected[] = $this->comment($ticket)->uuid();
    }
    $found = [];
    $last = $start;
    $pages = 0;
    do {
      $page = $this->log()->since($last, $this->actor, 2);
      self::assertFalse($page['full_read']);
      self::assertGreaterThan($last, $page['last']);
      $last = $page['last'];
      $found = [...$found, ...array_column($page['changes'], 'uuid')];
      $pages++;
    } while ($page['more']);
    self::assertGreaterThan(2, $pages);
    self::assertEqualsCanonicalizing($expected, array_values(array_unique($found)));
    self::assertSame($last, $this->log()->since($start, $this->actor, 500)['last']);
    self::assertSame(['changes' => [], 'last' => $last, 'more' => FALSE, 'full_read' => FALSE], $this->log()->since($last, $this->actor, 500));
  }

  /**
   * Several writes of one entity are one line with what counts for a client.
   */
  public function testOneLinePerEntity(): void {
    $changed = $this->ticket('S-10');
    $deleted = $this->ticket('S-11');
    $start = $this->current();
    $added = $this->ticket('S-12');
    foreach ([$changed, $deleted, $added] as $ticket) {
      $ticket->set('title', 'one')->save();
      $ticket->set('title', 'two')->save();
    }
    $deleted->delete();
    self::assertEquals([
      $changed->uuid() => 'bb_ticket changed',
      $deleted->uuid() => 'bb_ticket deleted',
      $added->uuid() => 'bb_ticket added',
    ], self::byUuid($this->log()->since($start, $this->actor, 500)));
  }

  /**
   * Nobody learns of entities in projects they do not read, also not deleted.
   */
  public function testHidesForeignProjects(): void {
    $start = $this->current();
    $hidden = $this->ticket('S-20', ['project_id' => $this->otherProject(FALSE)->id()]);
    $this->comment($hidden)->delete();
    $hidden->delete();
    $mine = $this->ticket('S-21');
    self::assertSame([$mine->uuid() => 'bb_ticket added'], self::byUuid($this->log()->since($start, $this->actor, 500)));
    [, $stranger] = $this->foreignWorkspace();
    self::assertSame([], $this->log()->since($start, $stranger, 500)['changes']);
    self::assertSame([], $this->log()->since(NULL, $stranger, 500)['changes']);
  }

  /**
   * A team seat without a rank in the workspace does not tell deletions.
   */
  public function testHidesDeletionsWithoutRankInTheWorkspace(): void {
    $reader = $this->account('seated');
    $this->addMembership($this->workspace, $reader, ['member']);
    $this->addMembership($this->entityTeam(), $reader);
    // The rank held elsewhere gives the permission, but not in this project.
    $elsewhere = $this->entity('bb_workspace', ['name' => 'elsewhere', 'slug' => 'elsewhere', 'owner_user_id' => 1]);
    $this->addMembership($elsewhere, $reader, ['guest']);
    $start = $this->current();
    $this->ticket('S-25')->delete();
    self::assertContains('bb_ticket deleted', self::byUuid($this->log()->since($start, $this->actor, 500)));
    self::assertSame([], $this->log()->since($start, $reader, 500)['changes']);
  }

  /**
   * A review is told only once it is readable.
   */
  public function testHidesPrivateReview(): void {
    $ticket = $this->ticket('S-30');
    $reader = $this->account('reader', ['skill_user']);
    $this->addMembership($this->workspace, $reader, ['contributor']);
    $this->addMembership($this->entityTeam(), $reader);
    $start = $this->current();
    $review = $this->review($ticket);
    self::assertInstanceOf(BbCommentInterface::class, $review);
    self::assertArrayNotHasKey($review->uuid(), self::byUuid($this->log()->since($start, $reader, 500)));
    $between = $this->current();
    foreach (['submit', 'accept'] as $transition) {
      $this->applyReviewTransition($review, $transition);
      $review->save();
    }
    // The next request of the reader has no access results cached.
    $this->container->get('entity_type.manager')->getAccessControlHandler('bb_comment')->resetCache();
    self::assertSame('bb_comment changed', self::byUuid($this->log()->since($between, $reader, 500))[$review->uuid()] ?? NULL);
    $draft = $this->review($ticket);
    $start = $this->current();
    $draft->delete();
    self::assertNotContains('bb_comment deleted', self::byUuid($this->log()->since($start, $this->actor, 500)));
  }

  /**
   * Who becomes the assignee learns of the submitted review they may now read.
   */
  public function testTellsReviewToNewAssignee(): void {
    $ticket = $this->ticket('S-35');
    $readers = [];
    foreach (['assignee', 'member'] as $name) {
      $readers[$name] = $this->account($name, ['skill_user']);
      $this->addMembership($this->workspace, $readers[$name], ['contributor']);
      $this->addMembership($this->entityTeam(), $readers[$name]);
    }
    $review = $this->review($ticket);
    self::assertInstanceOf(BbCommentInterface::class, $review);
    $this->applyReviewTransition($review, 'submit');
    $review->save();
    self::assertFalse($review->access('view', $readers['assignee']));
    $start = $this->current();
    $ticket->set('assignee_user_id', $readers['assignee']->id())->save();
    // The next request has neither access results nor the old ticket cached.
    $this->container->get('entity_type.manager')->getAccessControlHandler('bb_comment')->resetCache();
    $this->container->get('entity_type.manager')->getStorage('bb_comment')->resetCache();
    self::assertEquals([
      $ticket->uuid() => 'bb_ticket changed',
      $review->uuid() => 'bb_comment changed',
    ], self::byUuid($this->log()->since($start, $readers['assignee'], 500)));
    self::assertSame([$ticket->uuid() => 'bb_ticket changed'], self::byUuid($this->log()->since($start, $readers['member'], 500)));
  }

  /**
   * Nor is a review missed that is submitted while the assignee changes.
   */
  public function testTellsReviewSubmittedDuringTheAssignment(): void {
    $ticket = $this->ticket('S-36');
    $assignee = $this->account('assignee', ['skill_user']);
    $this->addMembership($this->workspace, $assignee, ['contributor']);
    $this->addMembership($this->entityTeam(), $assignee);
    $review = $this->review($ticket);
    $start = $this->current();
    $ticket->set('assignee_user_id', $assignee->id())->save();
    $assertTold = function (array $expected) use ($start, $assignee): void {
      $this->container->get('entity_type.manager')->getAccessControlHandler('bb_comment')->resetCache();
      $this->container->get('entity_type.manager')->getStorage('bb_comment')->resetCache();
      self::assertEquals($expected, self::byUuid($this->log()->since($start, $assignee, 500)));
    };
    // The draft of someone else gives no line.
    $assertTold([$ticket->uuid() => 'bb_ticket changed']);
    // The other save, whose own entry the client was asked past already.
    $this->container->get('database')->update('bb_comment')->fields(['review_state' => 'submitted'])->condition('id', $review->id())->execute();
    $assertTold([$ticket->uuid() => 'bb_ticket changed', $review->uuid() => 'bb_comment changed']);
  }

  /**
   * The team of the actor's project.
   */
  private function entityTeam(): EntityInterface {
    $team = $this->project->get('teams')->entity;
    self::assertNotNull($team);
    return $team;
  }

  /**
   * A moved ticket is gone for readers of the old project only.
   */
  public function testMovedTicket(): void {
    $ticket = $this->ticket('S-40');
    $this->comment($ticket);
    $hidden = $this->otherProject(FALSE);
    $start = $this->current();
    $ticket->set('project_id', $hidden->id())->save();
    self::assertSame([$ticket->uuid() => 'bb_ticket deleted'], self::byUuid($this->log()->since($start, $this->actor, 500)));
    $start = $this->current();
    $ticket->set('project_id', $this->project->id())->save();
    self::assertSame([$ticket->uuid() => 'bb_ticket added'], self::byUuid($this->log()->since($start, $this->actor, 500)));
  }

  /**
   * A number the log cannot answer from asks for a full read.
   */
  public function testAsksForFullRead(): void {
    $ticket = $this->ticket('S-50');
    $last = $this->current();
    foreach ([NULL, -1, $last + 1] as $number) {
      $answer = $this->log()->since($number, $this->actor, 500);
      self::assertTrue($answer['full_read'], var_export($number, TRUE));
      self::assertSame([$last, FALSE], [$answer['last'], $answer['more']]);
      self::assertSame([$ticket->uuid() => 'bb_ticket added'], self::byUuid($answer));
    }
    $newest = $this->ticket('S-51');
    self::assertSame([$newest->uuid()], array_column($this->log()->since(NULL, $this->actor, 1)['changes'], 'uuid'), 'The newest changes come.');
  }

  /**
   * Update, post-update and deploy hooks may write past the log.
   */
  public function testAsksForFullReadAfterUpdateHooks(): void {
    foreach (['system.schema' => 'bb_core', 'post_update' => 'existing_updates', 'deploy_hook' => 'existing_updates'] as $collection => $key) {
      $last = $this->current();
      self::assertFalse($this->log()->since($last, $this->actor, 1)['full_read']);
      $this->container->get('keyvalue')->get($collection)->set($key, ['ran_' . $collection]);
      $answer = $this->log()->since($last, $this->actor, 1);
      self::assertTrue($answer['full_read'], $collection);
      self::assertFalse($this->log()->since($answer['last'], $this->actor, 1)['full_read']);
    }
  }

  /**
   * Work that writes past the entity hooks is told as well.
   */
  public function testTellsWorkspaceTransferAndAccountDeletion(): void {
    $author = $this->account('author', ['skill_user']);
    $ticket = $this->ticket('S-60', ['owner_user_id' => $author->id()]);
    $comment = $this->comment($ticket);
    $comment->set('author', $author->id())->save();
    $start = $this->current();
    $this->container->get(UnknownUser::class)->takeOver((int) $author->id());
    $found = self::byUuid($this->log()->since($start, $this->actor, 500));
    self::assertSame('bb_ticket changed', $found[$ticket->uuid()] ?? NULL);
    self::assertSame('bb_comment changed', $found[$comment->uuid()] ?? NULL);

    foreach (['file', 'bb_invite', 'bb_ticket_template', 'bb_machine', 'bb_environment'] as $type) {
      $this->installEntitySchema($type);
    }
    $source = $this->workspace;
    self::assertInstanceOf(BbWorkspaceInterface::class, $source);
    $source->set('owner_user_id', $this->actor->id())->save();
    $target = $this->entity('bb_workspace', [
      'name' => 'target',
      'slug' => 'target',
      'owner_user_id' => $this->actor->id(),
    ]);
    self::assertInstanceOf(BbWorkspaceInterface::class, $target);
    $this->addMembership($target, $this->actor, ['contributor']);
    $start = $this->current();
    $this->container->get('bb_core.workspace_transfer')->transfer($source, $target, $this->actor);
    self::assertSame('bb_ticket changed', self::byUuid($this->log()->since($start, $this->actor, 500))[$ticket->uuid()] ?? NULL);
  }

}
