<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Ticket;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Tests\bb_core\Kernel\Tool\BakersToolTestBase;
use Drupal\Tests\bb_core\Kernel\Tool\ForeignWorkspaceTrait;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Ticket\TicketInputException;
use Drupal\bb_core\Ticket\TicketWriter;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Updating a ticket changes only the given fields, or nothing.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TicketWriterUpdateTest extends BakersToolTestBase {

  use ForeignWorkspaceTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_environment');
    Role::load('skill_user')->grantPermissions(['view bb_environment'])->save();
  }

  /**
   * The service under test.
   */
  private function writer(): TicketWriter {
    return $this->container->get('bb_core.ticket_writer');
  }

  /**
   * Updates as the current user and reads the result as that user.
   *
   * @param array<string, mixed> $values
   *   The changes, and the ticket's identifier or UUID as `ticket`.
   *
   * @return array<string, mixed>
   *   The projection of the saved ticket.
   */
  private function update(array $values): array {
    $account = $this->container->get('current_user')->getAccount();
    return $this->container->get('bb_core.ticket_payload')->project($this->writer()->update($values['ticket'], $values, $account), $account);
  }

  /**
   * Asserts that the current user's write is refused with this text.
   *
   * @param array<string, mixed> $values
   *   The changes, and the ticket's identifier or UUID as `ticket`.
   * @param string $message
   *   Part of the refusal.
   */
  private function assertRefused(array $values, string $message): void {
    try {
      $this->update($values);
    }
    catch (TicketInputException $e) {
      self::assertStringContainsString($message, $e->getMessage());
      return;
    }
    self::fail("The write is refused: $message");
  }

  /**
   * Reviewer operations preserve unrelated accounts and collapse duplicates.
   */
  public function testReviewerOperations(): void {
    $keep = $this->account('keep');
    $add = $this->account('add');
    foreach ([$keep, $add] as $account) {
      $this->addMembership($this->workspace, $account, ['contributor']);
    }
    $this->container->get('bb_core.workspace_read_scope')->reset();
    $ticket = $this->ticket('TU-reviewers', ['reviewers' => [$keep->id()]]);
    $this->update([
      'ticket' => $ticket->uuid(),
      'reviewers_add' => [$add->uuid(), $add->uuid(), $keep->uuid()],
    ]);
    self::assertSame([$keep->id(), $add->id()], array_column($this->reload($ticket)->get('reviewers')->getValue(), 'target_id'));
    $this->update([
      'ticket' => $ticket->uuid(),
      'reviewers_remove' => [$keep->uuid()],
    ]);
    $this->update([
      'ticket' => $ticket->uuid(),
      'reviewers_remove' => [$keep->uuid()],
    ]);
    self::assertSame([$add->id()], array_column($this->reload($ticket)->get('reviewers')->getValue(), 'target_id'));
    $read = $this->read($ticket);
    self::assertSame([['uuid' => $add->uuid(), 'name' => 'add', 'mail' => NULL, 'service_account' => FALSE]], $read['reviewers']);
    $update = $this->update(['ticket' => $ticket->uuid(), 'reviewers_add' => []]);
    self::assertSame($read['reviewers'], $update['reviewers']);
    $this->assertRefused([
      'ticket' => $ticket->uuid(),
      'reviewers_add' => [$add->uuid()],
      'reviewers_remove' => [$add->uuid()],
    ], 'both added and removed');
  }

  /**
   * Ineligible reviewers refuse the entire update without disclosing accounts.
   */
  public function testInvalidReviewersRollBack(): void {
    $foreign = $this->account('foreign');
    [$workspace] = $this->foreignWorkspace();
    $this->addMembership($workspace, $foreign, ['contributor']);
    $this->container->get('current_user')->setAccount($this->actor);
    $blocked = $this->account('blocked');
    $blocked->block()->save();
    $this->addMembership($this->workspace, $blocked, ['contributor']);
    $ticket = $this->ticket('TU-refused');
    foreach ([$this->container->get('uuid')->generate(), $foreign->uuid(), $blocked->uuid()] as $uuid) {
      foreach (['reviewers_add', 'reviewers_remove'] as $input) {
        $this->assertRefused([
          'ticket' => $ticket->uuid(),
          'title' => 'Not saved',
          'labels_add' => ['rolled-back'],
          $input => [$uuid],
        ], 'No such user can be a reviewer in this workspace.');
        self::assertSame('TU-refused', $this->reload($ticket)->label());
        self::assertSame([], $this->container->get('entity_type.manager')->getStorage('bb_term')->loadByProperties(['name' => 'rolled-back']));
      }
    }
  }

  /**
   * Links upsert in place with distinct omitted and empty title semantics.
   */
  public function testLinkOperations(): void {
    $ticket = $this->ticket('TU-links', [
      'links' => [
        ['uri' => 'https://example.test/keep', 'title' => 'Keep'],
        ['uri' => 'https://example.test/edit', 'title' => 'Old'],
      ],
    ]);
    $out = $this->update([
      'ticket' => $ticket->uuid(),
      'links_add' => [
        ['uri' => 'https://example.test/edit', 'title' => 'New'],
        ['uri' => 'https://example.test/added', 'title' => 'Added'],
        ['uri' => 'https://example.test/added'],
      ],
    ]);
    self::assertSame([
      ['uri' => 'https://example.test/keep', 'title' => 'Keep'],
      ['uri' => 'https://example.test/edit', 'title' => 'New'],
      ['uri' => 'https://example.test/added', 'title' => 'Added'],
    ], $out['links']);
    $out = $this->update([
      'ticket' => $ticket->uuid(),
      'links_add' => [['uri' => 'https://example.test/edit', 'title' => '']],
      'links_remove' => ['https://example.test/keep', 'https://example.test/absent'],
    ]);
    self::assertSame([
      ['uri' => 'https://example.test/edit', 'title' => ''],
      ['uri' => 'https://example.test/added', 'title' => 'Added'],
    ], $out['links']);
    self::assertSame($out['links'], $this->read($ticket)['links']);
    $this->assertRefused([
      'ticket' => $ticket->uuid(),
      'links_add' => [['uri' => 'https://example.test/edit']],
      'links_remove' => ['https://example.test/edit'],
    ], 'both added and removed');
    $this->assertRefused([
      'ticket' => $ticket->uuid(),
      'title' => 'Not saved',
      'links_add' => [['uri' => 'invalid uri']],
    ], 'links');
    self::assertSame('TU-links', $this->reload($ticket)->label());
  }

  /**
   * Empty lists keep data; readers and closed tickets cannot edit.
   */
  public function testMetadataAccessAndEmptyLists(): void {
    $ticket = $this->ticket('TU-access', [
      'reviewers' => [$this->actor->id()],
      'links' => [['uri' => 'https://example.test/keep', 'title' => 'Keep']],
    ]);
    $this->update([
      'ticket' => $ticket->uuid(),
      'reviewers_add' => [],
      'reviewers_remove' => [],
      'links_add' => [],
      'links_remove' => [],
    ]);
    self::assertCount(1, $this->reload($ticket)->get('links'));
    self::assertCount(1, $this->reload($ticket)->get('reviewers'));
    $this->actAsReader();
    foreach (['links_remove' => ['https://example.test/keep'], 'reviewers_add' => [$this->actor->uuid()]] as $input => $value) {
      $this->assertRefused(['ticket' => $ticket->uuid(), $input => $value], 'You may not change');
    }
    $this->container->get('current_user')->setAccount($this->actor);
    $ticket->set('state', 'done')->save();
    foreach (['links_remove' => ['https://example.test/keep'], 'reviewers_add' => [$this->actor->uuid()]] as $input => $value) {
      $this->assertRefused(['ticket' => $ticket->uuid(), $input => $value], 'closed');
    }
  }

  /**
   * An oversized update keeps the description, title and labels unchanged.
   */
  public function testDescriptionByteBudget(): void {
    $ticket = $this->ticket('TU-budget');
    $body = str_repeat('é', 3072);
    $values = ['ticket' => $ticket->uuid(), 'description' => $body];
    $out = $this->update($values);
    self::assertSame($body, $out['description']);
    $values['description'] .= 'x';
    $values['title'] = 'Must not change';
    $values['labels_add'] = ['oversized-update'];
    $this->assertRefused($values, 'description is 6145 UTF-8 bytes; limit 6144');
    $stored = $this->reload($ticket);
    self::assertSame($body, $stored->get('description')->value);
    self::assertSame('TU-budget', $stored->label());
    self::assertTrue($stored->get('labels')->isEmpty());
    self::assertSame([], $this->container->get('entity_type.manager')->getStorage('bb_term')->loadByProperties(['name' => 'oversized-update']));
    $cleared = $this->update([
      'ticket' => $ticket->uuid(),
      'description' => '',
    ]);
    self::assertNull($cleared['description']);
  }

  /**
   * A field left out of the call keeps its value.
   */
  public function testAbsentFieldIsKept(): void {
    $ticket = $this->ticket('TU-2', ['description' => ['value' => 'Original ask.', 'format' => 'bb_rich']]);
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'title' => 'Only the title',
    ]);
    self::assertSame('Original ask.', $out['description']);
    $stored = $this->reload($ticket);
    self::assertSame('Only the title', $stored->label());
    self::assertSame('Original ask.', $stored->get('description')->value);
  }

  /**
   * A priority is set, returned and cleared with 0.
   */
  public function testSetsAndClearsPriority(): void {
    $ticket = $this->ticket('TU-prio');
    $out = $this->update(['ticket' => $ticket->getIdentifier(), 'priority' => 3]);
    self::assertSame(3, $out['priority']);
    self::assertSame('3', (string) $this->reload($ticket)->get('priority')->value);
    $out = $this->update(['ticket' => $ticket->getIdentifier(), 'priority' => 0]);
    self::assertNull($out['priority']);
    self::assertTrue($this->reload($ticket)->get('priority')->isEmpty());
  }

  /**
   * An update without priority keeps it.
   */
  public function testAbsentPriorityIsKept(): void {
    $ticket = $this->ticket('TU-prio-kept', ['priority' => 2]);
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'title' => 'Renamed',
    ]);
    self::assertSame(2, $out['priority']);
    self::assertSame('2', (string) $this->reload($ticket)->get('priority')->value);
  }

  /**
   * Any priority but 0 to 3 is refused with the values; nothing is saved.
   */
  public function testInvalidPriorityIsRefused(): void {
    $ticket = $this->ticket('TU-prio-bad', ['priority' => 2]);
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'title' => 'Never saved',
      'priority' => 5,
    ], 'Priority must be 1 (High), 2 (Medium) or 3 (Low); 0 clears it.');
    $stored = $this->reload($ticket);
    self::assertSame('2', (string) $stored->get('priority')->value);
    self::assertSame('TU-prio-bad', $stored->label());
  }

  /**
   * A time estimate is set in seconds, returned and cleared with 0.
   */
  public function testSetsAndClearsTimeEstimate(): void {
    $ticket = $this->ticket('TU-estimate');
    $update = fn (int $seconds): array => $this->update([
      'ticket' => $ticket->getIdentifier(),
      'time_estimate' => $seconds,
    ]);
    $out = $update(23400);
    self::assertSame(23400, $out['time_estimate']);
    self::assertSame('23400', (string) $this->reload($ticket)->get('time_estimate')->value);
    $out = $update(0);
    self::assertNull($out['time_estimate']);
    self::assertTrue($this->reload($ticket)->get('time_estimate')->isEmpty());
  }

  /**
   * An update with the time estimate absent or null keeps it.
   */
  public function testAbsentTimeEstimateIsKept(): void {
    $ticket = $this->ticket('TU-estimate-kept', ['time_estimate' => 23400]);
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'title' => 'Renamed',
      'time_estimate' => NULL,
    ]);
    self::assertSame(23400, $out['time_estimate']);
    self::assertSame('23400', (string) $this->reload($ticket)->get('time_estimate')->value);
  }

  /**
   * A time estimate the column cannot hold is refused; nothing is saved.
   */
  public function testOutOfRangeTimeEstimateSavesNothing(): void {
    $ticket = $this->ticket('TU-estimate-bad', ['time_estimate' => 3600]);
    foreach ([-60, 2147483648] as $seconds) {
      $this->assertRefused([
        'ticket' => $ticket->getIdentifier(),
        'title' => 'Never saved',
        'time_estimate' => $seconds,
      ], 'Time estimate must be whole seconds from 0 to 2147483647; 0 clears it.');
      $stored = $this->reload($ticket);
      self::assertSame('3600', (string) $stored->get('time_estimate')->value);
      self::assertSame('TU-estimate-bad', $stored->label());
    }
  }

  /**
   * An origin is set, changed and returned; empty clears it, absent keeps it.
   */
  public function testSetsChangesAndClearsOrigin(): void {
    $ticket = $this->ticket('TU-origin');
    $update = fn (array $values): array => $this->update(['ticket' => $ticket->getIdentifier()] + $values);
    $out = $update(['origin' => ' https://github.com/a/b/issues/1 ']);
    self::assertSame('https://github.com/a/b/issues/1', $out['origin']);
    $out = $update(['origin' => 'https://jira.example.com/browse/LE-7']);
    self::assertSame('https://jira.example.com/browse/LE-7', $out['origin']);
    $out = $update(['title' => 'Renamed', 'origin' => NULL]);
    self::assertSame('https://jira.example.com/browse/LE-7', $out['origin']);
    self::assertSame('https://jira.example.com/browse/LE-7', $this->reload($ticket)->get('origin')->value);
    $out = $update(['origin' => '']);
    self::assertNull($out['origin']);
    self::assertTrue($this->reload($ticket)->get('origin')->isEmpty());
  }

  /**
   * An invalid origin, or a valid one beside a refused input, saves nothing.
   */
  public function testInvalidOriginSavesNothing(): void {
    $ticket = $this->ticket('TU-origin-bad', ['origin' => 'https://github.com/a/b/issues/1']);
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'title' => 'Never saved',
      'origin' => 'javascript:alert(1)',
    ], 'Origin must be a full http or https URL of at most 2048 characters.');
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'origin' => 'https://github.com/a/b/issues/2',
      'priority' => 9,
    ], 'Priority must be');
    $stored = $this->reload($ticket);
    self::assertSame('https://github.com/a/b/issues/1', $stored->get('origin')->value);
    self::assertSame('TU-origin-bad', $stored->label());
  }

  /**
   * A reader who may view but not edit the ticket cannot set its origin.
   */
  public function testReaderCannotSetOrigin(): void {
    $ticket = $this->ticket('TU-origin-reader', ['origin' => 'https://github.com/a/b/issues/1']);
    $this->actAsReader();
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'origin' => 'https://github.com/a/b/issues/2',
    ], 'You may not change origin of ticket');
    self::assertSame('https://github.com/a/b/issues/1', $this->reload($ticket)->get('origin')->value);
  }

  /**
   * A call without any changeable field is refused.
   */
  public function testNothingToChangeFails(): void {
    $ticket = $this->ticket('TU-3');
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
    ], 'Give a title, a description, a conductor, an assignee, labels to add or remove, frozen, a priority, a time estimate, an origin, environments or referenced tickets to add or remove, blockers to add or remove, a base branch, a parent or a milestone.');
    self::assertSame('TU-3', $this->reload($ticket)->label());
  }

  /**
   * An account outside the project cannot see the ticket at all.
   */
  public function testOutsiderCannotReadTicket(): void {
    $ticket = $this->ticket('TU-4');
    $this->container->get('current_user')->setAccount($this->account('outsider', ['skill_user']));
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'title' => 'Hijacked',
    ], 'does not exist or is not readable');
    self::assertSame('TU-4', $this->reload($ticket)->label());
  }

  /**
   * A reader without update access is refused with the fields named.
   */
  public function testReaderWithoutUpdateAccessFails(): void {
    $ticket = $this->ticket('TU-5');
    $this->actAsReader();
    self::assertSame('TU-5', $this->read($ticket)['title']);
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'title' => 'Renamed',
      'description' => 'Rewritten.',
    ], 'You may not change title, description of ticket');
    self::assertSame('TU-5', $this->reload($ticket)->label());
  }

  /**
   * Tickets with work in progress stay editable.
   */
  public function testTicketsInProgressAreUpdated(): void {
    foreach (['working', 'review'] as $state) {
      $ticket = $this->ticket("TU-$state", ['state' => $state]);
      $this->update([
        'ticket' => $ticket->getIdentifier(),
        'title' => "Updated in $state",
      ]);
      $stored = $this->reload($ticket);
      self::assertSame("Updated in $state", $stored->label());
      self::assertSame($state, $stored->get('state')->value);
    }
  }

  /**
   * A conductor of the ticket's project is assigned.
   */
  public function testAssignsConductorOfTicketProject(): void {
    $conductor = $this->conductor((int) $this->project->id());
    $ticket = $this->ticket('TU-7', ['assignee_user_id' => $this->actor->id()]);
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'conductor' => $conductor->uuid(),
    ]);
    self::assertSame($conductor->uuid(), $out['conductor']);
    self::assertSame('TU-7', $out['title']);
    self::assertSame((string) $conductor->id(), (string) $this->reload($ticket)->get('conductor_id')->target_id);
  }

  /**
   * A conductor of another project is refused by the project-match rule.
   */
  public function testConductorOfOtherProjectIsRefused(): void {
    $other = $this->container->get('entity_type.manager')->getStorage('bb_project')->create([
      'name' => 'other-project',
      'group_id' => $this->project->get('group_id')->target_id,
    ]);
    $other->save();
    $conductor = $this->conductor((int) $other->id());
    $ticket = $this->ticket('TU-8', ['assignee_user_id' => $this->actor->id()]);
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'title' => 'Not saved',
      'conductor' => $conductor->uuid(),
    ], 'conductor_id: The selected runner belongs to a different project');
    $stored = $this->reload($ticket);
    self::assertTrue($stored->get('conductor_id')->isEmpty());
    self::assertSame('TU-8', $stored->label());
  }

  /**
   * An unknown conductor UUID is refused before anything is set.
   */
  public function testUnknownConductorIsRefused(): void {
    $ticket = $this->ticket('TU-9');
    $uuid = '00000000-0000-4000-8000-000000000000';
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'conductor' => $uuid,
    ], "Conductor $uuid does not exist.");
    self::assertTrue($this->reload($ticket)->get('conductor_id')->isEmpty());
  }

  /**
   * Assigning a conductor fills an empty assignee with its owner.
   */
  public function testConductorFillsEmptyAssignee(): void {
    $conductor = $this->conductor((int) $this->project->id());
    $ticket = $this->ticket('TU-10');
    $this->update([
      'ticket' => $ticket->getIdentifier(),
      'conductor' => $conductor->uuid(),
    ]);
    self::assertSame((string) $this->actor->id(), (string) $this->reload($ticket)->get('assignee_user_id')->target_id);
  }

  /**
   * Changing the assignee by UUID keeps the conductor.
   */
  public function testAssigneeChangeKeepsConductor(): void {
    $member = $this->account('member');
    $this->addMembership($this->workspace, $member, ['contributor']);
    $this->container->get('bb_core.workspace_read_scope')->reset();
    $conductor = $this->conductor((int) $this->project->id());
    $ticket = $this->ticket('TU-assignee', [
      'assignee_user_id' => $this->actor->id(),
      'conductor_id' => $conductor->id(),
    ]);
    $out = $this->update([
      'ticket' => $ticket->uuid(),
      'assignee' => $member->uuid(),
    ]);
    self::assertSame(['uuid' => $member->uuid(), 'name' => 'member', 'mail' => NULL, 'service_account' => FALSE], $out['assignee']);
    self::assertSame($conductor->uuid(), $out['conductor']);
    $stored = $this->reload($ticket);
    self::assertSame((string) $member->id(), (string) $stored->get('assignee_user_id')->target_id);
    self::assertSame((string) $conductor->id(), (string) $stored->get('conductor_id')->target_id);
  }

  /**
   * An ineligible assignee refuses the entire update without disclosing it.
   */
  public function testIneligibleAssigneeRollsBack(): void {
    $foreign = $this->account('foreign');
    [$workspace] = $this->foreignWorkspace();
    $this->addMembership($workspace, $foreign, ['contributor']);
    $this->container->get('current_user')->setAccount($this->actor);
    $ticket = $this->ticket('TU-assignee-refused', ['assignee_user_id' => $this->actor->id()]);
    foreach ([$this->container->get('uuid')->generate(), $foreign->uuid()] as $uuid) {
      $this->assertRefused([
        'ticket' => $ticket->uuid(),
        'title' => 'Not saved',
        'labels_add' => ['rolled-back'],
        'assignee' => $uuid,
      ], 'No such user can be assigned in this workspace.');
      $stored = $this->reload($ticket);
      self::assertSame('TU-assignee-refused', $stored->label());
      self::assertSame((string) $this->actor->id(), (string) $stored->get('assignee_user_id')->target_id);
      self::assertSame([], $this->container->get('entity_type.manager')->getStorage('bb_term')->loadByProperties(['name' => 'rolled-back']));
    }
  }

  /**
   * Labels are removed by name; every other label stays in its order.
   */
  public function testRemovesNamedLabelsKeepingOthers(): void {
    $labels = array_map(fn ($name) => $this->term('label', $name)->id(), ['keep', 'Question', 'other']);
    $ticket = $this->ticket('TU-15', ['labels' => $labels]);
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'labels_remove' => ['Question'],
    ]);
    self::assertSame(['keep', 'other'], $out['labels']);
    $names = array_map(static fn ($term) => $term->label(), $this->reload($ticket)->get('labels')->referencedEntities());
    self::assertSame(['keep', 'other'], $names);
  }

  /**
   * Removing a label the ticket lacks changes nothing and creates no term.
   */
  public function testRemoveIgnoresAbsentNames(): void {
    $this->term('label', 'Question');
    $ticket = $this->ticket('TU-16', ['labels' => [$this->term('label', 'keep')->id()]]);
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'labels_remove' => ['Question', 'never-created'],
    ]);
    self::assertSame(['keep'], $out['labels']);
    self::assertSame([], $this->container->get('entity_type.manager')->getStorage('bb_term')->loadByProperties(['name' => 'never-created']));
  }

  /**
   * A name resolves through the lookup labels_add uses, not only its spelling.
   */
  public function testRemoveResolvesNamesLikeAdd(): void {
    $labels = array_map(fn ($name) => $this->term('label', $name)->id(), ['keep', 'Question']);
    $ticket = $this->ticket('TU-19', ['labels' => $labels]);
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'labels_remove' => ['question'],
    ]);
    self::assertSame(['keep'], $out['labels']);
  }

  /**
   * A reader without update access may not remove labels either.
   */
  public function testReaderCannotRemoveLabels(): void {
    $ticket = $this->ticket('TU-20', ['labels' => [$this->term('label', 'Question')->id()]]);
    $this->actAsReader();
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'labels_remove' => ['Question'],
    ], 'You may not change labels of ticket');
    self::assertFalse($this->reload($ticket)->get('labels')->isEmpty());
  }

  /**
   * An answer takes the question label off and unfreezes in one call.
   */
  public function testRemoveWithFrozenFalse(): void {
    $ticket = $this->ticket('TU-17', ['labels' => [$this->term('label', 'Question')->id()]]);
    $this->update([
      'ticket' => $ticket->getIdentifier(),
      'frozen' => TRUE,
    ]);
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'labels_remove' => ['Question'],
      'frozen' => FALSE,
    ]);
    self::assertFalse($out['frozen']);
    self::assertSame([], $out['labels']);
    $stored = $this->reload($ticket);
    self::assertFalse($stored->isFrozen());
    self::assertTrue($stored->get('labels')->isEmpty());
  }

  /**
   * A label named in both lists is refused and the ticket stays as it was.
   */
  public function testSameLabelAddedAndRemovedIsRefused(): void {
    $ticket = $this->ticket('TU-18', ['labels' => [$this->term('label', 'x')->id()]]);
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'labels_add' => ['x'],
      'labels_remove' => ['x'],
    ], 'Label x is both added and removed.');
    $names = array_map(static fn ($term) => $term->label(), $this->reload($ticket)->get('labels')->referencedEntities());
    self::assertSame(['x'], $names);
  }

  /**
   * Labels are added by name; existing labels stay and duplicates merge.
   */
  public function testAddsLabelsKeepingExistingOnes(): void {
    $keep = $this->term('label', 'keep');
    $this->term('label', 'agent:astra');
    $ticket = $this->ticket('TU-12', ['labels' => [$keep->id()]]);
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'labels_add' => ['agent:astra', 'keep', 'agent:astra'],
    ]);
    self::assertSame(['keep', 'agent:astra'], $out['labels']);
    $names = array_map(static fn ($term) => $term->label(), $this->reload($ticket)->get('labels')->referencedEntities());
    self::assertSame(['keep', 'agent:astra'], $names);
  }

  /**
   * A name whose key a renamed label holds attaches that label, in any case.
   */
  public function testAddResolvesTakenKeyToExistingLabel(): void {
    $this->term('label', 'Question')->set('name', 'Info')->save();
    foreach (['TU-21' => 'Question', 'TU-22' => 'QUESTION', 'TU-23' => 'question'] as $identifier => $name) {
      $out = $this->update([
        'ticket' => $this->ticket($identifier)->getIdentifier(),
        'labels_add' => [$name],
      ]);
      self::assertSame(['Info'], $out['labels'], $name);
    }
    $terms = $this->container->get('entity_type.manager')->getStorage('bb_term');
    self::assertCount(1, $terms->loadByProperties(['vid' => 'label', 'key' => 'question']));
  }

  /**
   * A refused update leaves neither the ticket change nor a new label behind.
   */
  public function testRefusedUpdateCreatesNoLabel(): void {
    $ticket = $this->ticket('TU-13');
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'title' => '',
      'labels_add' => ['brand-new'],
    ], 'title: ');
    self::assertTrue($this->reload($ticket)->get('labels')->isEmpty());
    self::assertSame([], $this->container->get('entity_type.manager')->getStorage('bb_term')->loadByProperties(['name' => 'brand-new']));
  }

  /**
   * A workspace guest may not create a label through labels_add.
   */
  public function testGuestCreatesNoLabel(): void {
    $ticket = $this->ticket('TU-14');
    $guest = $this->account('guest', ['skill_user']);
    $this->addMembership($this->workspace, $guest, ['guest']);
    $this->addMembership($this->project->get('teams')->entity, $guest);
    $this->container->get('current_user')->setAccount($guest);
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'labels_add' => ['brand-new'],
    ], 'may not create it');
    self::assertSame([], $this->container->get('entity_type.manager')->getStorage('bb_term')->loadByProperties(['name' => 'brand-new']));
  }

  /**
   * Freezing and unfreezing use the ticket's own freeze bookkeeping.
   */
  public function testFreezesAndUnfreezes(): void {
    $ticket = $this->ticket('TU-14');
    self::assertTrue($this->update([
      'ticket' => $ticket->getIdentifier(),
      'frozen' => TRUE,
    ])['frozen']);
    self::assertTrue($this->reload($ticket)->isFrozen());
    self::assertFalse($this->update([
      'ticket' => $ticket->getIdentifier(),
      'frozen' => FALSE,
    ])['frozen']);
    self::assertFalse($this->reload($ticket)->isFrozen());
  }

  /**
   * A closed ticket is refused with its own message.
   */
  public function testClosedTicketIsRefused(): void {
    $ticket = $this->ticket('TU-6', ['state' => 'done']);
    self::assertTrue($this->reload($ticket)->isClosed());
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'title' => 'Rewritten history',
    ], sprintf('Ticket %s is closed and can no longer be changed.', $ticket->getIdentifier()));
    self::assertSame('TU-6', $this->reload($ticket)->label());
  }

  /**
   * A closed ticket takes estimate and origin and stays closed, without a run.
   */
  public function testClosedTicketAcceptsEstimateAndOrigin(): void {
    $ticket = $this->ticket('TU-C1', ['state' => 'done']);
    $closed_date = $this->reload($ticket)->get('closed_date')->value;
    self::assertNotEmpty($closed_date);
    $update = fn (array $values): array => $this->update(['ticket' => $ticket->getIdentifier()] + $values);

    $out = $update(['time_estimate' => 23400, 'origin' => 'https://github.com/acme/app/issues/7']);
    self::assertSame(23400, $out['time_estimate']);
    self::assertSame('https://github.com/acme/app/issues/7', $out['origin']);
    $out = $update(['time_estimate' => 7200, 'origin' => 'https://jira.example.com/browse/LE-7']);
    self::assertSame(7200, $out['time_estimate']);
    self::assertSame('https://jira.example.com/browse/LE-7', $out['origin']);
    $stored = $this->reload($ticket);
    self::assertSame('7200', (string) $stored->get('time_estimate')->value);
    self::assertSame('https://jira.example.com/browse/LE-7', $stored->get('origin')->value);
    $out = $update(['time_estimate' => 0, 'origin' => '']);
    self::assertNull($out['time_estimate']);
    self::assertNull($out['origin']);

    $stored = $this->reload($ticket);
    self::assertTrue($stored->get('time_estimate')->isEmpty());
    self::assertTrue($stored->get('origin')->isEmpty());
    self::assertSame('done', $stored->get('state')->value);
    self::assertTrue($stored->isClosed());
    self::assertSame($closed_date, $stored->get('closed_date')->value);
    self::assertSame('TU-C1', $stored->label());
    self::assertSame([], $this->container->get('entity_type.manager')->getStorage('bb_run')->loadByProperties(['ticket_id' => $ticket->id()]));
  }

  /**
   * Any other input beside estimate or origin refuses the whole call.
   */
  public function testClosedTicketRefusesMixedCall(): void {
    $ticket = $this->ticket('TU-C2', ['state' => 'done']);
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'time_estimate' => 3600,
      'origin' => 'https://github.com/acme/app/issues/7',
      'title' => 'Rewritten history',
    ], sprintf('Ticket %s is closed and can no longer be changed.', $ticket->getIdentifier()));
    $stored = $this->reload($ticket);
    self::assertTrue($stored->get('time_estimate')->isEmpty());
    self::assertTrue($stored->get('origin')->isEmpty());
    self::assertSame('TU-C2', $stored->label());
  }

  /**
   * A closed ticket validates estimate and origin like an open one.
   */
  public function testClosedTicketValidatesLikeAnOpenOne(): void {
    $ticket = $this->ticket('TU-C3', [
      'state' => 'done',
      'time_estimate' => 3600,
      'origin' => 'https://github.com/acme/app/issues/7',
    ]);
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'time_estimate' => -1,
    ], 'Time estimate must be whole seconds from 0 to 2147483647; 0 clears it.');
    foreach (['ftp://x/1', 'https://example.com/' . str_repeat('a', 2029)] as $url) {
      $this->assertRefused([
        'ticket' => $ticket->getIdentifier(),
        'origin' => $url,
      ], 'Origin must be a full http or https URL of at most 2048 characters.');
    }
    $stored = $this->reload($ticket);
    self::assertSame('3600', (string) $stored->get('time_estimate')->value);
    self::assertSame('https://github.com/acme/app/issues/7', $stored->get('origin')->value);
  }

  /**
   * A reader who may view but not edit a closed ticket sets neither field.
   */
  public function testViewOnlyAccountCannotSetEstimateOnClosedTicket(): void {
    $ticket = $this->ticket('TU-C4', ['state' => 'done']);
    $this->actAsReader();
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'time_estimate' => 3600,
      'origin' => 'https://github.com/acme/app/issues/7',
    ], 'You may not change');
    $stored = $this->reload($ticket);
    self::assertTrue($stored->get('time_estimate')->isEmpty());
    self::assertTrue($stored->get('origin')->isEmpty());
  }

  /**
   * Referenced tickets are added by identifier or UUID, each one only once.
   */
  public function testAddsReferencedTicketsKeepingExisting(): void {
    $t1 = $this->ticket('TU-R1');
    $t2 = $this->ticket('TU-R2');
    $t3 = $this->ticket('TU-R3');
    $deployment = $this->ticket('TU-D1', ['referenced_tickets' => [$t1->id()]]);
    $out = $this->update([
      'ticket' => $deployment->getIdentifier(),
      'referenced_tickets_add' => [$t2->getIdentifier(), $t3->uuid(), $t1->getIdentifier()],
    ]);
    self::assertSame([$t1->getIdentifier(), $t2->getIdentifier(), $t3->getIdentifier()], $out['referenced_tickets']);
    $ids = array_column($this->reload($deployment)->get('referenced_tickets')->getValue(), 'target_id');
    self::assertSame([$t1->id(), $t2->id(), $t3->id()], array_map('strval', $ids));
  }

  /**
   * An unknown or unreadable referenced ticket is refused, naming it.
   */
  public function testUnknownReferencedTicketIsRefused(): void {
    $t1 = $this->ticket('TU-R4');
    $deployment = $this->ticket('TU-D2', ['referenced_tickets' => [$t1->id()]]);
    [$workspace] = $this->foreignWorkspace();
    $group = $this->entity('bb_group', ['name' => 'foreign-group', 'workspace_id' => $workspace->id()]);
    $project = $this->entity('bb_project', ['name' => 'foreign-project', 'group_id' => $group->id()]);
    $foreign = $this->ticket('FX-1', ['project_id' => $project->id()])->getIdentifier();
    $this->container->get('current_user')->setAccount($this->actor);
    foreach (['NOPE-1', $foreign] as $missing) {
      $this->assertRefused([
        'ticket' => $deployment->getIdentifier(),
        'referenced_tickets_add' => [$t1->getIdentifier(), $missing],
      ], "Ticket $missing does not exist or is not readable.");
    }
    $ids = array_column($this->reload($deployment)->get('referenced_tickets')->getValue(), 'target_id');
    self::assertSame([(string) $t1->id()], array_map('strval', $ids));
  }

  /**
   * Blockers are added by identifier or UUID; existing ones stay.
   */
  public function testAddsBlockersKeepingExisting(): void {
    $kept = $this->ticket('Kept');
    $byId = $this->ticket('By identifier');
    $byUuid = $this->ticket('By UUID');
    $ticket = $this->ticket('TU-B', ['blocked_by' => [$kept->id()]]);
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'blocked_by_add' => [$byId->getIdentifier(), $byUuid->uuid(), $kept->getIdentifier()],
    ]);
    self::assertSame([
      ['identifier' => $kept->getIdentifier(), 'title' => 'Kept', 'state' => 'qualification'],
      ['identifier' => $byId->getIdentifier(), 'title' => 'By identifier', 'state' => 'qualification'],
      ['identifier' => $byUuid->getIdentifier(), 'title' => 'By UUID', 'state' => 'qualification'],
    ], $out['blocked_by']);
    self::assertSame([$kept->id(), $byId->id(), $byUuid->id()], $this->blockerIds($ticket));
  }

  /**
   * Named blockers are removed; others stay and unknown names are ignored.
   */
  public function testRemovesNamedBlockersIgnoringUnknown(): void {
    $keep = $this->ticket('TU-B4');
    $drop = $this->ticket('TU-B5');
    $other = $this->ticket('TU-B6');
    $ticket = $this->ticket('TU-B7', ['blocked_by' => [$keep->id(), $drop->id()]]);
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'blocked_by_remove' => [$drop->uuid(), 'NOPE-1', $other->getIdentifier()],
    ]);
    self::assertSame([$keep->getIdentifier()], array_column($out['blocked_by'], 'identifier'));
    self::assertSame([$keep->id()], $this->blockerIds($ticket));
  }

  /**
   * One ticket in both lists is refused, also when named two ways.
   */
  public function testSameBlockerAddedAndRemovedIsRefused(): void {
    $blocker = $this->ticket('TU-B8');
    $ticket = $this->ticket('TU-B9', ['blocked_by' => [$blocker->id()]]);
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'blocked_by_add' => [$blocker->getIdentifier()],
      'blocked_by_remove' => [$blocker->uuid()],
    ], 'A blocker is both added and removed.');
    self::assertSame([$blocker->id()], $this->blockerIds($ticket));
  }

  /**
   * A cycle or the ticket itself is refused; nothing of the call is saved.
   */
  public function testBlockerCycleRollsBack(): void {
    $first = $this->ticket('TU-C1');
    $second = $this->ticket('TU-C2', ['blocked_by' => [$first->id()]]);
    $other = $this->ticket('TU-C3');
    foreach ([$second, $first] as $blocker) {
      $this->assertRefused([
        'ticket' => $first->getIdentifier(),
        'title' => 'Not saved',
        'blocked_by_add' => [$other->getIdentifier(), $blocker->getIdentifier()],
      ], 'would create a blocked_by cycle');
    }
    self::assertSame('TU-C1', $this->reload($first)->label());
    self::assertSame([], $this->blockerIds($first));
    self::assertSame([$first->id()], $this->blockerIds($second));
  }

  /**
   * Blockers of another project, closed or unreadable ones are refused.
   */
  public function testIneligibleBlockersAreRefused(): void {
    $kept = $this->ticket('TU-E0');
    $ticket = $this->ticket('TU-E', ['blocked_by' => [$kept->id()]]);
    $project = $this->entity('bb_project', [
      'name' => 'other-project',
      'group_id' => $this->project->get('group_id')->target_id,
      'teams' => [$this->project->get('teams')->target_id],
    ]);
    $other = $this->ticket('TU-OTHER', ['project_id' => $project->id()])->getIdentifier();
    $done = $this->ticket('TU-DONE', ['state' => 'done'])->getIdentifier();
    [$workspace] = $this->foreignWorkspace();
    $group = $this->entity('bb_group', ['name' => 'foreign-group', 'workspace_id' => $workspace->id()]);
    $foreignProject = $this->entity('bb_project', ['name' => 'foreign-project', 'group_id' => $group->id()]);
    $foreign = $this->ticket('FX-B', ['project_id' => $foreignProject->id()])->getIdentifier();
    $this->container->get('current_user')->setAccount($this->actor);
    foreach ([
      $other => 'Choose open blocking tickets from this ticket',
      $done => 'Choose open blocking tickets from this ticket',
      $foreign => "Ticket $foreign does not exist or is not readable.",
      'NOPE-2' => 'Ticket NOPE-2 does not exist or is not readable.',
    ] as $blocker => $message) {
      $this->assertRefused([
        'ticket' => $ticket->getIdentifier(),
        'blocked_by_add' => [$blocker],
      ], $message);
    }
    self::assertSame([$kept->id()], $this->blockerIds($ticket));
  }

  /**
   * A reader without update access may not change blockers.
   */
  public function testReaderCannotSetBlockers(): void {
    $blocker = $this->ticket('TU-R-B1');
    $ticket = $this->ticket('TU-R-B2', ['blocked_by' => [$blocker->id()]]);
    $id = $ticket->getIdentifier();
    $this->actAsReader();
    foreach (['blocked_by_add' => [$blocker->getIdentifier()], 'blocked_by_remove' => [$blocker->getIdentifier()]] as $input => $value) {
      $this->assertRefused(['ticket' => $id, $input => $value], "You may not change blocked_by of ticket $id");
    }
    self::assertSame([$blocker->id()], $this->blockerIds($ticket));
  }

  /**
   * A base branch is set and cleared; an invalid one saves nothing.
   */
  public function testBaseBranchSetAndCleared(): void {
    $ticket = $this->ticket('TU-BB');
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'base_branch' => 'develop',
    ]);
    self::assertSame('develop', $out['base_branch']);
    self::assertSame('develop', $this->reload($ticket)->get('base_branch')->value);
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'title' => 'Not saved',
      'base_branch' => 'bad..branch',
    ], 'base_branch_override');
    self::assertSame('TU-BB', $this->reload($ticket)->label());
    self::assertSame('develop', $this->reload($ticket)->get('base_branch')->value);
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'base_branch' => '',
    ]);
    self::assertSame('main', $out['base_branch']);
    self::assertTrue($this->reload($ticket)->get('base_branch_override')->isEmpty());
  }

  /**
   * A parent and an own base branch exclude each other; one call may swap them.
   */
  public function testParentAndBaseBranchExcludeEachOther(): void {
    $epic = $this->ticket('TU-X-E');
    $branch = (string) $epic->get('branch_name')->value;
    $child = $this->ticket('TU-X-C', ['parent_id' => $epic->id()]);
    $based = $this->ticket('TU-X-B', ['base_branch_override' => 'develop']);
    foreach ([
      [$child, ['base_branch' => 'next']],
      [$based, ['parent' => $epic->getIdentifier()]],
    ] as [$ticket, $change]) {
      $label = $ticket->label();
      $this->assertRefused(
        ['ticket' => $ticket->getIdentifier(), 'title' => 'Not saved'] + $change,
        $branch . ', and cannot have its own. Leave base_branch empty.',
      );
      self::assertSame($label, $this->reload($ticket)->label());
    }
    self::assertTrue($this->reload($child)->get('base_branch_override')->isEmpty());
    self::assertTrue($this->reload($based)->get('parent_id')->isEmpty());

    $out = $this->update(['ticket' => $based->getIdentifier(), 'parent' => $epic->getIdentifier(), 'base_branch' => '']);
    self::assertSame($branch, $out['base_branch']);
    $out = $this->update(['ticket' => $based->getIdentifier(), 'parent' => '', 'base_branch' => 'develop']);
    self::assertNull($out['parent']);
    self::assertSame('develop', $out['base_branch']);
  }

  /**
   * A ticket stored with both keeps both when another field changes.
   */
  public function testStoredParentAndBaseBranchAreKept(): void {
    $epic = $this->ticket('TU-K-E');
    $ticket = $this->ticket('TU-K', ['parent_id' => $epic->id(), 'base_branch_override' => 'develop']);
    $out = $this->update(['ticket' => $ticket->getIdentifier(), 'title' => 'Renamed']);
    self::assertSame('develop', $out['base_branch']);
    self::assertSame($epic->getIdentifier(), $out['parent']['identifier']);
    self::assertSame('Renamed', $this->reload($ticket)->label());
  }

  /**
   * Environments and referenced tickets are removed; others stay.
   */
  public function testRemovesEnvironmentsAndReferencedTickets(): void {
    $keepEnv = $this->environment('keep-env');
    $dropEnv = $this->environment('drop-env');
    $this->environment('absent-env');
    $keep = $this->ticket('TU-RM-K');
    $drop = $this->ticket('TU-RM-D');
    $absent = $this->ticket('TU-RM-A');
    $ticket = $this->ticket('TU-RM', [
      'environments' => [$keepEnv->id(), $dropEnv->id()],
      'referenced_tickets' => [$keep->id(), $drop->id()],
    ]);
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'environments_remove' => [$dropEnv->uuid(), 'absent-env', 'no-such-env'],
      'referenced_tickets_remove' => [$drop->getIdentifier(), $absent->uuid(), 'NOPE-1'],
    ]);
    self::assertSame(['keep-env'], $out['environments']);
    self::assertSame([$keep->getIdentifier()], $out['referenced_tickets']);
    self::assertSame(['keep-env'], $this->environmentNames($ticket));
    foreach ([
      ['environments_add' => ['keep-env'], 'environments_remove' => [$keepEnv->uuid()]],
      ['referenced_tickets_add' => [$keep->getIdentifier()], 'referenced_tickets_remove' => [$keep->uuid()]],
    ] as $both) {
      $this->assertRefused(['ticket' => $ticket->getIdentifier()] + $both, 'both added and removed');
    }
    self::assertSame([(string) $keep->id()], array_map('strval', array_column($this->reload($ticket)->get('referenced_tickets')->getValue(), 'target_id')));
  }

  /**
   * Base branch and parent stay while a run is active, in review or closed.
   */
  public function testBranchChangeRefusedWhileWorkDependsOnIt(): void {
    $epic = $this->ticket('TU-G-E');
    $conductor = $this->conductor((int) $this->project->id());
    $cases = [
      'claimed run' => [[], 'claimed', 'has an active run'],
      'running run' => [[], 'running', 'has an active run'],
      'review' => [['state' => 'review'], NULL, 'is in review'],
      'closed' => [['state' => 'done'], NULL, 'is closed'],
    ];
    foreach ($cases as $name => [$values, $run, $reason]) {
      $ticket = $this->ticket("TU-G $name", $values);
      if ($run !== NULL) {
        $this->entity('bb_run', ['ticket_id' => $ticket->id(), 'conductor_id' => $conductor->id(), 'state' => $run]);
      }
      foreach (['base_branch' => 'develop', 'parent' => $epic->getIdentifier()] as $input => $value) {
        $this->assertRefused([
          'ticket' => $ticket->getIdentifier(),
          'title' => 'Not saved',
          $input => $value,
        ], $reason);
      }
      $stored = $this->reload($ticket);
      self::assertSame("TU-G $name", $stored->label(), $name);
      self::assertTrue($stored->get('base_branch_override')->isEmpty(), $name);
      self::assertTrue($stored->get('parent_id')->isEmpty(), $name);
    }
    // Control: a finished run or a lapsed claim does not hold the branch.
    $ticket = $this->ticket('TU-G free');
    $this->entity('bb_run', ['ticket_id' => $ticket->id(), 'conductor_id' => $conductor->id(), 'state' => 'done']);
    $this->entity('bb_run', [
      'ticket_id' => $ticket->id(),
      'conductor_id' => $conductor->id(),
      'state' => 'claimed',
      'claim_expires_at' => 1,
    ]);
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'parent' => $epic->getIdentifier(),
    ]);
    self::assertSame((string) $epic->get('branch_name')->value, $out['base_branch']);
  }

  /**
   * A parent is set and cleared; the base branch follows.
   */
  public function testParentSetAndCleared(): void {
    $epic = $this->ticket('TU-PA-E');
    $other = $this->ticket('TU-PA-O');
    $ticket = $this->ticket('TU-PA');
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'parent' => $epic->getIdentifier(),
    ]);
    self::assertSame(['identifier' => $epic->getIdentifier(), 'title' => 'TU-PA-E', 'state' => 'qualification'], $out['parent']);
    self::assertSame((string) $epic->get('branch_name')->value, $out['base_branch']);
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'parent' => $other->uuid(),
    ]);
    self::assertSame($other->getIdentifier(), $out['parent']['identifier']);
    self::assertSame((string) $other->get('branch_name')->value, $out['base_branch']);
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'parent' => '',
    ]);
    self::assertNull($out['parent']);
    self::assertSame('main', $out['base_branch']);
    self::assertTrue($this->reload($ticket)->get('parent_id')->isEmpty());
  }

  /**
   * A parent of another project, a cycle or an unreadable one saves nothing.
   */
  public function testIneligibleParentIsRefused(): void {
    $kept = $this->ticket('TU-PR-K');
    $ticket = $this->ticket('TU-PR', ['parent_id' => $kept->id()]);
    $child = $this->ticket('TU-PR-C', ['parent_id' => $ticket->id()]);
    $project = $this->entity('bb_project', [
      'name' => 'other-project',
      'group_id' => $this->project->get('group_id')->target_id,
      'teams' => [$this->project->get('teams')->target_id],
    ]);
    $other = $this->ticket('TU-PR-OTHER', ['project_id' => $project->id()])->getIdentifier();
    [$workspace] = $this->foreignWorkspace();
    $group = $this->entity('bb_group', ['name' => 'foreign-group', 'workspace_id' => $workspace->id()]);
    $foreignProject = $this->entity('bb_project', ['name' => 'foreign-project', 'group_id' => $group->id()]);
    $foreign = $this->ticket('FX-P', ['project_id' => $foreignProject->id()])->getIdentifier();
    $this->container->get('current_user')->setAccount($this->actor);
    foreach ([
      $other => 'parent_id',
      $child->getIdentifier() => 'parent_id',
      $ticket->getIdentifier() => 'parent_id',
      $foreign => "Ticket $foreign does not exist or is not readable.",
    ] as $parent => $message) {
      $this->assertRefused([
        'ticket' => $ticket->getIdentifier(),
        'title' => 'Not saved',
        'parent' => $parent,
      ], $message);
    }
    $stored = $this->reload($ticket);
    self::assertSame('TU-PR', $stored->label());
    self::assertSame((string) $kept->id(), (string) $stored->get('parent_id')->target_id);
  }

  /**
   * The stored blocker ids of a ticket, in order.
   *
   * @return array<string>
   *   Ticket ids as strings.
   */
  private function blockerIds(BbTicketInterface $ticket): array {
    return array_map('strval', array_column($this->reload($ticket)->get('blocked_by')->getValue(), 'target_id'));
  }

  /**
   * A reader without update access may not stamp a ticket; the error names it.
   */
  public function testReaderCannotStamp(): void {
    $this->environment('staging');
    $ref = $this->ticket('TU-R5')->getIdentifier();
    $ticket = $this->ticket('TU-D3');
    $id = $ticket->getIdentifier();
    $this->actAsReader();
    $this->assertRefused([
      'ticket' => $id,
      'environments_add' => ['staging'],
    ], "You may not change environments of ticket $id");
    $this->assertRefused([
      'ticket' => $id,
      'referenced_tickets_add' => [$ref],
    ], "You may not change referenced_tickets of ticket $id");
    $stored = $this->reload($ticket);
    self::assertTrue($stored->get('environments')->isEmpty());
    self::assertTrue($stored->get('referenced_tickets')->isEmpty());
  }

  /**
   * Environments are added by name or UUID; existing ones stay.
   */
  public function testAddsEnvironmentsKeepingExisting(): void {
    $a = $this->environment('alpha');
    $this->environment('beta');
    $c = $this->environment('gamma');
    $ticket = $this->ticket('TU-E1', ['environments' => [$a->id()]]);
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'environments_add' => ['beta', $c->uuid()],
    ]);
    self::assertSame(['alpha', 'beta', 'gamma'], $out['environments']);
    self::assertSame(['alpha', 'beta', 'gamma'], $this->environmentNames($ticket));
  }

  /**
   * Adding an environment the ticket already has changes nothing.
   */
  public function testAddingPresentEnvironmentChangesNothing(): void {
    $a = $this->environment('alpha');
    $ticket = $this->ticket('TU-E2', ['environments' => [$a->id()]]);
    $out = $this->update([
      'ticket' => $ticket->getIdentifier(),
      'environments_add' => ['alpha', $a->uuid()],
    ]);
    self::assertSame(['alpha'], $out['environments']);
    self::assertSame(['alpha'], $this->environmentNames($ticket));
  }

  /**
   * An environment outside the ticket's project is refused, naming it.
   */
  public function testEnvironmentOfOtherProjectIsRefused(): void {
    $a = $this->environment('alpha');
    $other = $this->container->get('entity_type.manager')->getStorage('bb_project')->create([
      'name' => 'other-project',
      'group_id' => $this->project->get('group_id')->target_id,
    ]);
    $other->save();
    $foreign = $this->environment('production', (int) $other->id());
    $ticket = $this->ticket('TU-E3', ['environments' => [$a->id()]]);
    foreach (['production', $foreign->uuid(), 'nowhere'] as $value) {
      $this->assertRefused([
        'ticket' => $ticket->getIdentifier(),
        'environments_add' => [$value],
      ], "Environment $value is not one of the project’s environments.");
    }
    self::assertSame(['alpha'], $this->environmentNames($ticket));
  }

  /**
   * A closed done ticket refuses an environment like any other edit.
   */
  public function testClosedTicketRefusesEnvironments(): void {
    $this->environment('production');
    $ticket = $this->ticket('TU-E4', ['state' => 'done']);
    self::assertTrue($this->reload($ticket)->isClosed());
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'environments_add' => ['production'],
    ], sprintf('Ticket %s is closed and can no longer be changed.', $ticket->getIdentifier()));
    self::assertSame([], $this->environmentNames($ticket));
  }

  /**
   * A session agent outside the run scope cannot stamp a closed done ticket.
   */
  public function testSessionAgentCannotStampOutOfScopeDoneTicket(): void {
    $this->environment('production');
    $ticket = $this->ticket('TU-E5', ['state' => 'done']);
    $etm = $this->container->get('entity_type.manager');
    $etm->getStorage('user_role')->create(['id' => 'session_agent', 'label' => 'Session agent'])->save();
    Role::load('session_agent')->grantPermissions([
      'view bb_ticket', 'view bb_project', 'view bb_environment', 'write bakers via session scope',
    ])->save();
    $agent = $this->account('agent', ['session_agent']);
    $this->addMembership($this->workspace, $agent, ['member']);
    $this->addMembership($this->project->get('teams')->entity, $agent);
    $this->container->get('current_user')->setAccount($agent);
    self::assertFalse($this->container->get('bb_core.write_scope')->isTicketInScope($agent, (int) $ticket->id()));
    $this->assertRefused([
      'ticket' => $ticket->getIdentifier(),
      'environments_add' => ['production'],
    ], sprintf('Ticket %s is closed and can no longer be changed.', $ticket->getIdentifier()));
    self::assertSame([], $this->environmentNames($ticket));
  }

  /**
   * An environment of the given project, or of the actor's project.
   */
  private function environment(string $name, ?int $project_id = NULL): ContentEntityInterface {
    return $this->entity('bb_environment', [
      'name' => $name,
      'project_id' => $project_id ?? $this->project->id(),
    ]);
  }

  /**
   * The stored ticket's environment names, in order.
   *
   * @return array<string>
   *   Environment names.
   */
  private function environmentNames(BbTicketInterface $ticket): array {
    return array_map(static fn ($env) => (string) $env->label(), $this->reload($ticket)->get('environments')->referencedEntities());
  }

  /**
   * Acts as a reading-team member who may view but not update tickets.
   */
  private function actAsReader(): void {
    $etm = $this->container->get('entity_type.manager');
    $etm->getStorage('user_role')->create(['id' => 'viewer', 'label' => 'Viewer'])->save();
    Role::load('viewer')->grantPermissions(['view bb_ticket', 'view bb_project'])->save();
    $reader = $this->account('reader', ['viewer']);
    foreach ($etm->getStorage('bb_team')->loadByProperties(['name' => 'tool-team']) as $team) {
      $this->addMembership($team, $reader);
    }
    $this->container->get('current_user')->setAccount($reader);
  }

  /**
   * An active conductor in the given project, owned by the actor.
   */
  private function conductor(int $project_id): ContentEntityInterface {
    $conductor = $this->container->get('entity_type.manager')->getStorage('bb_conductor')->create([
      'conductor_id' => $this->randomMachineName(),
      'label' => "conductor-$project_id",
      'owner_user_id' => $this->actor->id(),
      'active' => TRUE,
      'status' => 'online',
      'project_id' => $project_id,
    ]);
    assert($conductor instanceof ContentEntityInterface);
    $conductor->save();
    return $conductor;
  }

  /**
   * A field the user may not edit refuses the update, naming the field.
   */
  public function testUneditableFieldIsRefused(): void {
    $this->enableModules(['bb_property_access_test']);
    $ticket = $this->ticket('TU-private', [
      'reviewers' => [$this->actor->id()],
      'links' => [['uri' => 'https://example.test/private', 'title' => 'Private']],
    ]);
    $this->container->get('state')->set('bb_property_access_test.denied', ['edit' => ['reviewers', 'links']]);
    $this->assertRefused(['ticket' => $ticket->uuid(), 'reviewers_remove' => [$this->actor->uuid()]], 'You may not change reviewers of ticket');
    $this->assertRefused(['ticket' => $ticket->uuid(), 'links_remove' => ['https://example.test/private']], 'You may not change links of ticket');
    self::assertCount(1, $this->reload($ticket)->get('links'));
  }

  /**
   * The stored ticket as the current user sees it.
   *
   * @return array<string, mixed>
   *   The full projection.
   */
  private function read(BbTicketInterface $ticket): array {
    return $this->container->get('bb_core.ticket_payload')->project($this->reload($ticket), $this->container->get('current_user'));
  }

}
