<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_activity\Kernel;

use Drupal\Tests\bb_core\Kernel\OgScopeFixtureTrait;
use Drupal\Tests\bb_core\Kernel\ReviewStateTrait;
use Drupal\bb_activity\Entity\BbActivity;
use Drupal\bb_core\Entity\BbCommentInterface;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Entity\BbVocabulary;
use Drupal\bb_core\Ticket\ReadyToTestLabel;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\ui_patterns\SourcePluginBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Requested and completed reviews are activities of their own.
 */
#[Group('bb_activity')]
#[RunTestsInSeparateProcesses]
final class ReviewActivityTest extends KernelTestBase {

  use OgScopeFixtureTrait;
  use ReviewStateTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og', 'link', 'text', 'filter', 'island',
    'ui_patterns',
    'bb_core', 'bb_activity',
  ];

  /**
   * The project the tickets belong to.
   */
  private int $projectId;

  /**
   * Workspace contributors keyed by role.
   *
   * @var array<string, \Drupal\user\UserInterface>
   */
  private array $people = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_workspace', 'bb_group', 'bb_team',
      'bb_project', 'bb_ticket', 'bb_activity', 'bb_notification_setting', 'bb_comment', 'bb_run', 'bb_term',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user']);
    $this->installOgScopeFixture();
    BbVocabulary::create(['id' => 'label', 'label' => 'label'])->save();
    // Uid 1 bypasses access checks, so it is never one of the people below.
    $this->createUser([], 'root');
    $this->container->get('router.builder')->rebuild();
    $storage = fn (string $type) => $this->container->get('entity_type.manager')->getStorage($type);
    $workspace = $storage('bb_workspace')->create(['name' => 'ws', 'slug' => 'ws']);
    $workspace->save();
    $group = $storage('bb_group')->create(['name' => 'g', 'workspace_id' => $workspace->id()]);
    $group->save();
    $project = $storage('bb_project')->create(['name' => 'p', 'key' => 'REV', 'group_id' => $group->id()]);
    $project->save();
    self::assertInstanceOf(BbProjectInterface::class, $project);
    $this->projectId = (int) $project->id();
    foreach (['owner', 'assignee', 'reviewer', 'second', 'reader'] as $name) {
      $account = $this->createUser(['access user profiles'], $name);
      self::assertInstanceOf(UserInterface::class, $account);
      $this->addMembership($workspace, $account, ['contributor']);
      $this->seatOnProjectTeam($project, $account);
      $this->people[$name] = $account;
    }
  }

  /**
   * Adding reviewers to a ticket that is not ready to test records nothing.
   */
  public function testAddingReviewersBeforeReadyToTestRecordsNothing(): void {
    $ticket = $this->ticket([$this->people['reviewer']->id()]);
    $ticket->set('reviewers', [$this->people['reviewer']->id(), $this->people['second']->id()])->save();
    self::assertSame([], $this->rows($ticket, 'review_requested'));
  }

  /**
   * Becoming ready to test makes one row that lists every reviewer.
   */
  public function testBecomingReadyToTestRequestsEveryReviewer(): void {
    $ticket = $this->ticket([$this->people['reviewer']->id(), $this->people['second']->id()]);
    $this->setCurrentUser($this->people['owner']);
    $this->ready($ticket)->save();
    $ticket->set('title', 'renamed')->save();
    $rows = $this->rows($ticket, 'review_requested');
    self::assertCount(1, $rows);
    self::assertSame($this->uids('reviewer', 'second'), $this->accounts($rows[0]));
    self::assertSame((int) $this->people['owner']->id(), (int) $rows[0]->get('actor')->target_id);
  }

  /**
   * A reviewer added while the ticket is ready is requested; removals are not.
   */
  public function testReviewerAddedWhileReadyIsRequestedAndRemovalsAreSilent(): void {
    $ticket = $this->ticket([$this->people['reviewer']->id()]);
    $this->ready($ticket)->save();
    $ticket->set('reviewers', [$this->people['reviewer']->id(), $this->people['second']->id()])->save();
    $ticket->set('reviewers', [])->save();
    $ticket->set('title', 'renamed')->save();
    $rows = $this->rows($ticket, 'review_requested');
    self::assertCount(2, $rows);
    self::assertSame($this->uids('reviewer'), $this->accounts($rows[0]));
    self::assertSame($this->uids('second'), $this->accounts($rows[1]));
  }

  /**
   * A save that makes the ticket ready and moves it to review records both.
   */
  public function testReadyWhileChangingStateRecordsBothRows(): void {
    $ticket = $this->ticket([$this->people['reviewer']->id()]);
    $this->ready($ticket)->set('state', 'review')->save();
    self::assertCount(1, $this->rows($ticket, 'status_changed'));
    self::assertCount(1, $this->rows($ticket, 'review_requested'));
  }

  /**
   * A ticket created ready to test requests the reviewers named on it.
   */
  public function testReviewersOfTicketCreatedReadyAreRequested(): void {
    $ticket = $this->ticket([$this->people['reviewer']->id()], TRUE);
    self::assertCount(1, $this->rows($ticket, 'created'));
    $rows = $this->rows($ticket, 'review_requested');
    self::assertCount(1, $rows);
    self::assertSame($this->uids('reviewer'), $this->accounts($rows[0]));
  }

  /**
   * A submitted review is addressed to the requester and the assignee.
   */
  public function testSubmittedReviewIsAddressedToRequesterAndAssignee(): void {
    $ticket = $this->ticket([$this->people['reviewer']->id()]);
    $this->setCurrentUser($this->people['owner']);
    $this->ready($ticket)->save();
    $this->setCurrentUser($this->people['reviewer']);
    $review = $this->draft($ticket);
    self::assertSame([], $this->rows($ticket, 'review_completed'), 'A draft is not a completed review.');
    $this->applyReviewTransition($review, 'submit');
    $review->save();

    $rows = $this->rows($ticket, 'review_completed');
    self::assertCount(1, $rows);
    self::assertSame((string) $review->id(), (string) $rows[0]->get('comment_id')->target_id);
    self::assertSame($this->uids('owner', 'assignee'), $this->accounts($rows[0]));
    self::assertSame((int) $this->people['reviewer']->id(), (int) $rows[0]->get('actor')->target_id);
  }

  /**
   * An assignee who asked for the review is addressed once.
   */
  public function testRequesterWhoIsAssigneeIsAddressedOnce(): void {
    $ticket = $this->ticket([$this->people['reviewer']->id()]);
    $this->setCurrentUser($this->people['assignee']);
    $this->ready($ticket)->save();
    $this->submitAs($ticket, 'reviewer');
    self::assertSame($this->uids('assignee'), $this->accounts($this->rows($ticket, 'review_completed')[0]));
  }

  /**
   * An assignee who reviews is not told about their own review.
   */
  public function testReviewerWhoIsAssigneeIsNotAddressed(): void {
    $ticket = $this->ticket([$this->people['assignee']->id()]);
    $this->setCurrentUser($this->people['owner']);
    $this->ready($ticket)->save();
    $this->submitAs($ticket, 'assignee');
    self::assertSame($this->uids('owner'), $this->accounts($this->rows($ticket, 'review_completed')[0]));
  }

  /**
   * Without a request anybody made, the assignee is the one to tell.
   */
  public function testWithoutRequesterTheAssigneeIsAddressed(): void {
    // Never ready to test, so no request names the reviewer.
    $ticket = $this->ticket([$this->people['reviewer']->id()]);
    $this->setCurrentUser($this->people['reviewer']);
    $review = $this->draft($ticket);
    $this->applyReviewTransition($review, 'submit');
    $review->save();
    $rows = $this->rows($ticket, 'review_completed');
    self::assertSame($this->uids('assignee'), $this->accounts($rows[0]));
  }

  /**
   * The feed names the requested reviewers and links the submitted review.
   */
  public function testTheFeedNamesReviewersAndLinksTheReview(): void {
    $ticket = $this->ticket([$this->people['reviewer']->id(), $this->people['second']->id()]);
    $this->setCurrentUser($this->people['owner']);
    $this->ready($ticket)->save();
    $this->setCurrentUser($this->people['reviewer']);
    $review = $this->draft($ticket);
    $this->applyReviewTransition($review, 'submit');
    $review->save();

    $this->setCurrentUser($this->people['assignee']);
    $requested = $this->line($this->rows($ticket, 'review_requested')[0]);
    self::assertSame('review', $requested['tag']);
    self::assertSame('requested a review from reviewer, second', $requested['statement']);
    self::assertSame('human', $requested['role']);
    $completed = $this->line($this->rows($ticket, 'review_completed')[0]);
    self::assertSame('completed a review', $completed['statement']);
    self::assertSame(['Review'], array_column($completed['links'], 'title'));
  }

  /**
   * The addressed accounts are visible only to a reader who may view each.
   */
  public function testTheAccountsFieldFollowsAccountAccess(): void {
    $ticket = $this->ticket([$this->people['reviewer']->id()], TRUE);
    $row = $this->rows($ticket, 'review_requested')[0];
    $stranger = $this->createUser([], 'stranger');
    self::assertInstanceOf(UserInterface::class, $stranger);
    self::assertTrue($row->get('accounts')->access('view', $this->people['reader']));
    self::assertFalse($row->get('accounts')->access('view', $stranger));
  }

  /**
   * Submits a review written by the named person.
   */
  private function submitAs(BbTicketInterface $ticket, string $name): void {
    $this->setCurrentUser($this->people[$name]);
    $review = $this->draft($ticket);
    $this->applyReviewTransition($review, 'submit');
    $review->save();
  }

  /**
   * A ticket owned by owner and assigned to assignee.
   *
   * @param list<int|string|null> $reviewers
   *   Reviewers named on create.
   * @param bool $ready
   *   Whether it is created ready to test.
   */
  private function ticket(array $reviewers = [], bool $ready = FALSE): BbTicketInterface {
    $ticket = $this->container->get('entity_type.manager')->getStorage('bb_ticket')->create([
      'title' => 'review-activity',
      'workflow' => 'bb_work',
      'state' => 'working',
      'project_id' => $this->projectId,
      'owner_user_id' => $this->people['owner']->id(),
      'assignee_user_id' => $this->people['assignee']->id(),
      'reviewers' => $reviewers,
    ]);
    self::assertInstanceOf(BbTicketInterface::class, $ticket);
    if ($ready) {
      $this->ready($ticket);
    }
    $ticket->save();
    return $ticket;
  }

  /**
   * Labels the unsaved ticket ready to test.
   */
  private function ready(BbTicketInterface $ticket): BbTicketInterface {
    self::assertTrue($this->container->get(ReadyToTestLabel::class)->add($ticket));
    return $ticket;
  }

  /**
   * A saved review draft of the current user.
   */
  private function draft(BbTicketInterface $ticket): BbCommentInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_comment');
    $review = $storage->create([
      'bundle' => 'review',
      'ticket_id' => $ticket->id(),
      'author' => $this->container->get('current_user')->id(),
      'body' => ['value' => 'looks good', 'format' => 'plain_text'],
      'type' => 'comment',
    ]);
    self::assertInstanceOf(BbCommentInterface::class, $review);
    $review->save();
    $review = $storage->loadUnchanged($review->id());
    self::assertInstanceOf(BbCommentInterface::class, $review);
    return $review;
  }

  /**
   * The ticket's rows of one kind, oldest first.
   *
   * @return list<\Drupal\bb_activity\Entity\BbActivity>
   *   The rows.
   */
  private function rows(BbTicketInterface $ticket, string $kind): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_activity');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('ticket_id', $ticket->id())
      ->condition('kind', $kind)
      ->sort('id')
      ->execute();
    $storage->resetCache();
    return array_values(array_filter($storage->loadMultiple($ids), static fn ($row): bool => $row instanceof BbActivity));
  }

  /**
   * The account IDs a row is addressed to.
   *
   * @return list<int>
   *   Account IDs, in stored order.
   */
  private function accounts(BbActivity $row): array {
    return array_values(array_map(static fn (array $item): int => (int) $item['target_id'], $row->get('accounts')->getValue()));
  }

  /**
   * The IDs of named people.
   *
   * @return list<int>
   *   Account IDs, in argument order.
   */
  private function uids(string ...$names): array {
    return array_values(array_map(fn (string $name): int => (int) $this->people[$name]->id(), $names));
  }

  /**
   * One row rendered as the feed does, for the current user.
   *
   * @return array<string, mixed>
   *   The event component's props.
   */
  private function line(BbActivity $activity): array {
    $schema = $this->container->get('plugin.manager.ui_patterns_prop_type')->getDefinition('slot')['schema'];
    $source = $this->container->get('plugin.manager.ui_patterns_source')
      ->createInstance('bb_activity_event', SourcePluginBase::buildConfiguration('slot', $schema, ['source' => []], []));
    self::assertInstanceOf(SourcePluginBase::class, $source);
    $source->setContextValue('entity', $activity);
    $build = $source->getPropValue();
    self::assertIsArray($build);
    return $build['#props'];
  }

}
