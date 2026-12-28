<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\bb_track\Entity\Submission;
use Drupal\bb_track\Entity\Worklog;
use Drupal\bb_track\WeekCellEditor;
use Drupal\bb_track\WeekSheetCell;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The entries of one week cell are edited together, all or nothing.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class WeekCellEditorTest extends WorkTimeTestBase {

  use BillingSheetFixtureTrait;

  private const string UUID = '6f1c1c52-6c0e-4a53-9a0e-0d8a0c6f7a11';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_track_billing_sheet');
  }

  /**
   * One Apply changes, removes and adds; a proposed entry stays proposed.
   */
  public function testApplyStoresEverythingTogetherAndBooksNothing(): void {
    $kept = $this->entry(2700);
    $removed = $this->entry(900);
    $proposed = $this->proposed('p1');
    $errors = $this->editor()->apply($this->cell(), [
      $kept->id() => ['duration' => '1:00', 'description' => ' Refined ', 'non_billable' => TRUE] + $this->posted($kept),
      $removed->id() => ['removed' => TRUE] + $this->posted($removed),
      $proposed->id() => ['duration' => '0:30'] + $this->posted($proposed),
      self::UUID => $this->fresh('0:20', 'Added'),
    ]);

    self::assertSame([], $errors);
    $rows = $this->editor()->entries($this->cell());
    self::assertSame([
      [3600, 'Refined', 'recorded', TRUE],
      [1800, 'Meeting', 'proposed', FALSE],
      [1200, 'Added', 'recorded', FALSE],
    ], array_map(static fn (Worklog $row): array => [
      (int) $row->get('duration_seconds')->value,
      $row->get('description')->value,
      $row->get('state')->value,
      $row->isNonBillable(),
    ], $rows));
    self::assertSame(self::UUID, $rows[2]->uuid());
    self::assertEquals($this->accountId, $rows[2]->get('account_id')->target_id);
  }

  /**
   * Errors are collected per entry and field, and nothing is stored.
   */
  public function testErrorsPerEntryAndFieldStoreNothing(): void {
    $first = $this->entry(2700);
    $second = $this->entry(900);
    $posted = [
      $first->id() => ['duration' => '3:75'] + $this->posted($first),
      $second->id() => ['removed' => TRUE] + $this->posted($second),
      self::UUID => $this->fresh('0:00', '  '),
    ];
    $expected = [
      $first->id() => ['duration' => 'Enter duration as whole hours or hours:minutes, for example 8, 0:30 or 1:15.'],
      self::UUID => [
        'duration' => 'Duration must be between 0:01 and 24:00.',
        'description' => 'Enter a description of the work.',
      ],
    ];
    self::assertSame($expected, $this->editor()->check($this->cell(), $posted));
    self::assertSame($expected, $this->editor()->apply($this->cell(), $posted));
    self::assertSame([2700, 900], $this->durations());
    $long = [
      $first->id() => ['description' => str_repeat('a', 2001)] + $this->posted($first),
      $second->id() => $this->posted($second),
    ];
    self::assertSame([$first->id() => ['description' => 'Description cannot exceed 2000 characters.']], $this->editor()->apply($this->cell(), $long));
  }

  /**
   * An entry changed, removed or added elsewhere refuses the whole Apply.
   */
  public function testChangesElsewhereAreRefused(): void {
    $first = $this->entry(2700);
    $second = $this->entry(900);
    $posted = [
      $first->id() => ['duration' => '1:00'] + $this->posted($first),
      $second->id() => ['description' => 'Mine'] + $this->posted($second),
    ];
    $changed = $this->load($second);
    $changed->set('description', 'Theirs')->save();
    $stale = 'This entry changed. Reload the week.';
    self::assertSame([$second->id() => ['' => $stale]], $this->editor()->apply($this->cell(), $posted));

    $this->load($second)->delete();
    self::assertSame([$second->id() => ['' => $stale]], $this->editor()->apply($this->cell(), $posted));

    unset($posted[$second->id()]);
    $this->entry(600);
    self::assertSame(['' => ['' => 'Another entry was added to this day. Reload the week.']], $this->editor()->apply($this->cell(), $posted));
    self::assertSame([2700, 600], $this->durations());
  }

  /**
   * A repeated post neither adds nor removes nor refuses anything.
   */
  public function testRepeatedPostIsNoop(): void {
    $kept = $this->entry(2700);
    $removed = $this->entry(900);
    $posted = [
      $kept->id() => ['duration' => '1:00'] + $this->posted($kept),
      $removed->id() => ['removed' => TRUE] + $this->posted($removed),
      self::UUID => $this->fresh('0:20', 'Added'),
    ];
    self::assertSame([], $this->editor()->apply($this->cell(), $posted));
    self::assertSame([], $this->editor()->apply($this->cell(), $posted));
    self::assertSame([3600, 1200], $this->durations());
  }

  /**
   * An entry of another day or person cannot be reached through the cell.
   */
  public function testEntriesOutsideTheCellAreRefused(): void {
    $own = $this->entry(2700);
    $other_day = $this->entry(1800, '2026-08-04');
    $foreign = $this->entry(1800, '2026-08-03', $this->peer);
    foreach ([$other_day, $foreign] as $outside) {
      $posted = [$own->id() => $this->posted($own), $outside->id() => ['duration' => '5:00'] + $this->posted($outside)];
      self::assertSame([$outside->id() => ['' => 'This entry changed. Reload the week.']], $this->editor()->apply($this->cell(), $posted));
      $posted[$outside->id()] = ['removed' => TRUE] + $this->posted($outside);
      self::assertSame([], $this->editor()->apply($this->cell(), $posted));
      self::assertEquals(1800, $this->load($outside)->get('duration_seconds')->value);
    }
    // A new entry cannot take over a stored UUID either.
    $posted = [$own->id() => $this->posted($own), $foreign->uuid() => $this->fresh('0:30', 'Mine')];
    self::assertSame([$foreign->uuid() => ['' => 'The time entry could not be saved. Try again.']], $this->editor()->apply($this->cell(), $posted));
    self::assertCount(1, $this->editor()->entries($this->cell()));
  }

  /**
   * Billed and approved entries refuse other values and removal.
   */
  public function testLockedEntriesStay(): void {
    $billed = $this->entry(2700);
    $this->sheets()->bill($this->sheets()->create($this->account(), '2026-08-03', '2026-08-03', NULL, NULL), 'INV-1');
    $approved = $this->entry(1800);
    $this->container->get('database')->update('bb_track_worklog')->fields(['state' => 'approved'])->condition('id', $approved->id())->execute();
    $open = $this->entry(900);
    $locked = [
      $billed->id() => ['duration' => '9:00', 'description' => '', 'non_billable' => TRUE] + $this->posted($billed),
      $approved->id() => ['duration' => '9:00', 'non_billable' => TRUE] + $this->posted($approved),
    ];
    $change = [$open->id() => ['duration' => '0:30'] + $this->posted($open)];
    $stale = ['' => 'This entry changed. Reload the week.'];
    self::assertSame([$billed->id() => $stale, $approved->id() => $stale], $this->editor()->apply($this->cell(), $locked + $change));
    self::assertSame([2700, 1800, 900], $this->durations());

    $locked = [$billed->id() => $this->posted($billed), $approved->id() => $this->posted($approved)];
    self::assertSame([], $this->editor()->apply($this->cell(), $locked + $change));
    self::assertSame([2700, 1800, 1800], $this->durations());
    self::assertSame([TRUE, TRUE, FALSE], array_map(WeekCellEditor::isLocked(...), $this->editor()->entries($this->cell())));

    foreach ([$billed, $approved] as $entry) {
      $posted = $locked + [$open->id() => $this->posted($this->load($open))];
      $posted[$entry->id()] = ['removed' => TRUE] + $this->posted($entry);
      self::assertSame([$entry->id() => ['' => 'This entry can no longer be changed.']], $this->editor()->apply($this->cell(), $posted));
    }
    self::assertCount(3, $this->durations());
  }

  /**
   * An entry on a draft sheet is editable but stays billable.
   */
  public function testDraftSheetMemberStaysBillable(): void {
    $entry = $this->entry(2700);
    $this->sheets()->create($this->account(), '2026-08-03', '2026-08-03', NULL, NULL);
    $posted = ['duration' => '1:00', 'non_billable' => TRUE] + $this->posted($entry);
    self::assertSame(
      [$entry->id() => ['non_billable' => 'This entry is on a billing sheet and stays billable.']],
      $this->editor()->apply($this->cell(), [$entry->id() => $posted]),
    );
    self::assertSame([], $this->editor()->apply($this->cell(), [$entry->id() => ['non_billable' => FALSE] + $posted]));
    self::assertSame([3600], $this->durations());
  }

  /**
   * An entry added while a proposal is reviewed joins it, not a foreign one.
   */
  public function testAddedEntryJoinsTheReviewedProposal(): void {
    $proposed = $this->proposed('p1');
    $submission = (int) $proposed->get('submission_id')->target_id;
    $post = [$proposed->id() => $this->posted($proposed), self::UUID => $this->fresh('0:20', 'Added')];
    self::assertSame([], $this->editor()->apply($this->cell(), $post, $submission));
    $added = $this->editor()->entries($this->cell())[1];
    self::assertSame('proposed', $added->get('state')->value);
    self::assertEquals($submission, $added->get('submission_id')->target_id);

    $this->container->get('current_user')->setAccount($this->peer);
    self::assertSame([], $this->editor()->apply($this->cell(), ['0d0ab1a6-52a5-4b0b-8f0c-3b7e2c1f9d22' => $this->fresh('0:20', 'Mine')], $submission));
    $mine = $this->editor()->entries($this->cell())[0];
    self::assertSame('recorded', $mine->get('state')->value);
    self::assertTrue($mine->get('submission_id')->isEmpty());
  }

  /**
   * Replacing the last proposed entry keeps the proposal open.
   */
  public function testReplacingTheLastProposedEntryStaysProposed(): void {
    $proposed = $this->proposed('p1');
    $submission = (int) $proposed->get('submission_id')->target_id;
    $post = [
      $proposed->id() => ['removed' => TRUE] + $this->posted($proposed),
      self::UUID => $this->fresh('0:20', 'Instead'),
    ];
    self::assertSame([], $this->editor()->apply($this->cell(), $post, $submission));
    $rows = $this->editor()->entries($this->cell());
    self::assertCount(1, $rows);
    self::assertSame('proposed', $rows[0]->get('state')->value);
    self::assertSame('proposed', Submission::load($submission)?->get('state')->value);
  }

  /**
   * A removed proposed entry is not proposed again from the same source.
   */
  public function testRemovedProposedEntryKeepsItsSource(): void {
    $proposed = $this->proposed('p1');
    self::assertSame([], $this->editor()->apply($this->cell(), [$proposed->id() => ['removed' => TRUE] + $this->posted($proposed)]));
    self::assertSame([], $this->editor()->entries($this->cell()));
    try {
      $this->proposed('p1');
      self::fail('Not refused.');
    }
    catch (\DomainException $error) {
      self::assertStringContainsString('This source was already recorded.', $error->getMessage());
    }
    self::assertSame([], $this->editor()->entries($this->cell()));
  }

  /**
   * The service under test.
   */
  private function editor(): WeekCellEditor {
    return $this->container->get('bb_track.week_cell_editor');
  }

  /**
   * The project's cell without a ticket on Monday.
   */
  private function cell(): WeekSheetCell {
    return new WeekSheetCell('2026-08-03', (int) $this->project->id(), NULL, '', NULL, NULL);
  }

  /**
   * A stored recorded entry, freshly loaded.
   */
  private function entry(int $seconds, string $date = '2026-08-03', ?UserInterface $owner = NULL): Worklog {
    return $this->load($this->worklog($date, ['seconds' => $seconds, 'owner' => ($owner ?? $this->employee)->id()]));
  }

  /**
   * An entry the employee's own proposal suggests for the cell.
   */
  private function proposed(string $key): Worklog {
    $proposal = Submission::create(['state' => 'proposed']);
    $proposal->save();
    return $this->container->get('bb_track.activity_input')->input(['submission_id' => (int) $proposal->id()] + $this->activity($key));
  }

  /**
   * What the dialog posts for an untouched entry.
   *
   * @return array{version: string, duration: string, description: string, non_billable: bool, removed: bool}
   *   Posted values.
   */
  private function posted(Worklog $entry): array {
    return [
      'version' => $entry->version(),
      'duration' => sprintf('%d:%02d', intdiv((int) $entry->get('duration_seconds')->value, 3600), (int) $entry->get('duration_seconds')->value % 3600 / 60),
      'description' => (string) $entry->get('description')->value,
      'non_billable' => $entry->isNonBillable(),
      'removed' => FALSE,
    ];
  }

  /**
   * What the dialog posts for an added entry.
   *
   * @return array{version: string, duration: string, description: string, non_billable: bool, removed: bool}
   *   Posted values.
   */
  private function fresh(string $duration, string $description): array {
    return [
      'version' => '',
      'duration' => $duration,
      'description' => $description,
      'non_billable' => FALSE,
      'removed' => FALSE,
    ];
  }

  /**
   * The cell's stored seconds, oldest entry first.
   *
   * @return list<int>
   *   Seconds.
   */
  private function durations(): array {
    return array_map(static fn (Worklog $row): int => (int) $row->get('duration_seconds')->value, $this->editor()->entries($this->cell()));
  }

  /**
   * The stored entry.
   */
  private function load(Worklog $entry): Worklog {
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->loadUnchanged($entry->id());
    assert($stored instanceof Worklog);
    return $stored;
  }

}
