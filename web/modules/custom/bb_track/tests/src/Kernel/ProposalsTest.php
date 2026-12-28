<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\bb_track\Entity\Submission;
use Drupal\bb_track\Entity\Worklog;
use Drupal\bb_track\Proposals;
use Drupal\bb_track\WeekSheet;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * AI proposals stay unbooked, editable by their owner and discardable.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class ProposalsTest extends WorkTimeTestBase {

  /**
   * Discard removes the proposed rows, closes the proposal and is repeatable.
   */
  public function testDiscardRemovesRowsAndBlocksResurrection(): void {
    $proposal = Submission::create(['state' => 'proposed']);
    $proposal->save();
    $input = $this->activity('d1') + ['submission_id' => (int) $proposal->id()];
    $this->container->get('bb_track.activity_input')->input($input);
    self::assertSame(1, $this->discardAll($proposal));
    self::assertSame(0, $this->discardAll($proposal));
    self::assertSame('discarded', Submission::load($proposal->id())->get('state')->value);
    self::assertSame([], $this->visibleWorklogIds());
    $this->expectException(\DomainException::class);
    $this->container->get('bb_track.activity_input')->input($input);
  }

  /**
   * Another employee cannot discard a proposal.
   */
  public function testForeignDiscardIsRejected(): void {
    $proposal = Submission::create(['state' => 'proposed']);
    $proposal->save();
    $this->container->get('current_user')->setAccount($this->peer);
    try {
      $this->proposals()->discard([(int) $proposal->id()], Proposals::digest([]));
      self::fail('A peer must not discard a foreign proposal.');
    }
    catch (\DomainException) {
    }
    self::assertSame('proposed', Submission::load($proposal->id())->get('state')->value);
  }

  /**
   * The owner edits a proposed row like recorded time but cannot book it.
   */
  public function testOwnerEditsProposedRowButCannotBookIt(): void {
    $proposal = Submission::create(['state' => 'proposed']);
    $proposal->save();
    $row = $this->container->get('bb_track.activity_input')
      ->input($this->activity('edit') + ['submission_id' => (int) $proposal->id()]);
    $row = Worklog::load($row->id());
    $row->set('duration_seconds', 3600)->set('description', 'Refined')->save();
    self::assertEquals(3600, Worklog::load($row->id())->get('duration_seconds')->value);
    $row = Worklog::load($row->id());
    $row->set('state', 'recorded');
    $this->expectException(\DomainException::class);
    $row->save();
  }

  /**
   * Ordinary creates join only own, open submissions in the matching state.
   */
  public function testOrdinaryCreateJoinsOnlyOpenOwnSubmissions(): void {
    $proposal = Submission::create(['state' => 'proposed']);
    $proposal->save();
    $this->manualRow(['submission_id' => $proposal->id(), 'state' => 'proposed'])->save();
    try {
      $this->manualRow(['submission_id' => $proposal->id(), 'state' => 'recorded'])->save();
      self::fail('A recorded row cannot join a proposal.');
    }
    catch (\DomainException) {
    }
    $draft = Submission::create();
    $draft->save();
    $this->manualRow(['submission_id' => $draft->id()])->save();
    $draft->set('state', 'submitted')->save();
    $this->expectException(\DomainException::class);
    $this->manualRow(['submission_id' => $draft->id()])->save();
  }

  /**
   * A discarded day can come back: the same entries, still proposed.
   */
  public function testDiscardedDayComesBackUnchanged(): void {
    [$proposal, $monday, $tuesday] = $this->twoDays();
    $manual = $this->manualRow(['submission_id' => $proposal->id(), 'state' => 'proposed']);
    $manual->save();
    $before = [$monday->version(), $this->fresh($manual)?->version()];
    $undo = $this->discardDay('2026-08-03');
    self::assertEqualsCanonicalizing([(int) $monday->id(), (int) $manual->id()], $undo['ids']);
    self::assertSame(9000, $undo['seconds']);
    self::assertSame([(int) $tuesday->id()], $this->liveIds());
    self::assertSame('proposed', $this->state($proposal));
    // The agent's retry neither revives nor repeats a discarded entry.
    $this->container->get('bb_track.activity_input')->input($this->activity('monday') + ['submission_id' => (int) $proposal->id()]);
    self::assertSame([(int) $tuesday->id()], $this->liveIds());

    $this->proposals()->restore($undo);
    self::assertCount(3, $this->liveIds());
    self::assertSame($before, [$this->fresh($monday)?->version(), $this->fresh($manual)?->version()]);
  }

  /**
   * Discarding the last day closes the proposal; undo opens it again.
   */
  public function testUndoAfterTheLastDayReopensTheProposal(): void {
    [$proposal] = $this->twoDays();
    $this->discardDay('2026-08-03');
    $undo = $this->discardDay('2026-08-04');
    self::assertSame('discarded', $this->state($proposal));
    $this->proposals()->restore($undo);
    self::assertSame('proposed', $this->state($proposal));
  }

  /**
   * With recorded time the proposal becomes a draft; undo reopens it.
   */
  public function testProposalWithRecordedTimeEndsAsDraft(): void {
    [$proposal] = $this->twoDays();
    $this->saveDay('2026-08-03');
    $undo = $this->discardDay('2026-08-04');
    self::assertSame('draft', $this->state($proposal));
    $this->proposals()->restore($undo);
    self::assertSame('proposed', $this->state($proposal));
  }

  /**
   * Whole discard keeps recorded time, which stays submittable.
   */
  public function testWholeDiscardKeepsRecordedTime(): void {
    [$proposal, $monday, $tuesday] = $this->twoDays();
    $this->saveDay('2026-08-03');
    self::assertSame(1, $this->discardAll($proposal));
    self::assertSame('recorded', $this->fresh($monday)?->get('state')->value);
    self::assertSame([(int) $monday->id()], $this->liveIds());
    self::assertNotNull($this->fresh($tuesday), 'The source stays known.');
    self::assertSame('draft', $this->state($proposal));
  }

  /**
   * Deleting the last proposed entry closes the proposal as well.
   */
  public function testDeletingTheLastEntryClosesTheProposal(): void {
    [$proposal, $monday, $tuesday] = $this->twoDays();
    $this->fresh($monday)?->delete();
    self::assertSame('proposed', $this->state($proposal));
    $this->fresh($tuesday)?->delete();
    self::assertSame('discarded', $this->state($proposal));
  }

  /**
   * Undo is refused as a whole when a cell of the day holds time again.
   */
  public function testUndoRefusedWhenTheCellHoldsTimeAgain(): void {
    $this->twoDays();
    $undo = $this->discardDay('2026-08-03');
    $this->manualRow([])->save();
    $live = $this->liveIds();
    $this->assertRefused(fn () => $this->proposals()->restore($undo));
    self::assertSame($live, $this->liveIds());
  }

  /**
   * Time that shared the cell from the start does not block Undo.
   */
  public function testUndoBesideTimeThatWasThereBefore(): void {
    $this->twoDays();
    $this->manualRow([])->save();
    $undo = $this->discardDay('2026-08-03');
    $this->proposals()->restore($undo);
    self::assertCount(3, $this->liveIds());
  }

  /**
   * Undo is refused once the week is submitted.
   */
  public function testUndoRefusedAfterSubmit(): void {
    [$proposal] = $this->twoDays();
    $this->saveDay('2026-08-03');
    $undo = $this->discardDay('2026-08-04');
    Submission::load($proposal->id())->set('state', 'submitted')->save();
    $this->assertRefused(fn () => $this->proposals()->restore($undo));
    self::assertSame('submitted', $this->state($proposal));
  }

  /**
   * An old Undo cannot bring back a proposal that was discarded since.
   */
  public function testUndoRefusedAfterTheWholeProposalWasDiscarded(): void {
    [$proposal] = $this->twoDays();
    $undo = $this->discardDay('2026-08-03');
    $this->discardAll($proposal);
    $this->assertRefused(fn () => $this->proposals()->restore($undo));
    self::assertSame([], $this->liveIds());
  }

  /**
   * The same holds when recorded time left the discarded proposal a draft.
   */
  public function testUndoRefusedAfterTheRemainingDaysWereDiscarded(): void {
    [$proposal, $monday] = $this->twoDays();
    $this->manualRow(['submission_id' => $proposal->id(), 'state' => 'proposed', 'work_date' => '2026-08-05'])->save();
    $this->saveDay('2026-08-03');
    $undo = $this->discardDay('2026-08-04');
    $this->discardAll($proposal);
    $this->assertRefused(fn () => $this->proposals()->restore($undo));
    self::assertSame([(int) $monday->id()], $this->liveIds());
    self::assertSame('draft', $this->state($proposal));
  }

  /**
   * Saving or clearing the other days is no discard: Undo still works.
   */
  public function testUndoAfterTheOtherDaysWereSettled(): void {
    foreach (['save', 'clear'] as $how) {
      [$proposal, , $tuesday] = $this->twoDays($how);
      $undo = $this->discardDay('2026-08-03');
      $how === 'save' ? $this->saveDay('2026-08-04') : $this->fresh($tuesday)?->delete();
      self::assertSame($how === 'save' ? 'draft' : 'discarded', $this->state($proposal));
      $this->proposals()->restore($undo);
      self::assertSame('proposed', $this->state($proposal));
      array_map(fn (int $id) => Worklog::load($id)?->delete(), $this->liveIds());
    }
  }

  /**
   * Another employee can neither discard nor restore a day.
   */
  public function testForeignUndoIsRefused(): void {
    $this->twoDays();
    $undo = $this->discardDay('2026-08-03');
    $this->container->get('current_user')->setAccount($this->peer);
    $this->assertRefused(fn () => $this->proposals()->restore($undo));
    $this->container->get('current_user')->setAccount($this->employee);
    self::assertCount(1, $this->liveIds());
  }

  /**
   * A discard of entries other than the ones seen changes nothing.
   */
  public function testOutdatedDiscardChangesNothing(): void {
    [$proposal, $monday] = $this->twoDays();
    $seen = Proposals::digest($this->proposals()->proposed([(int) $proposal->id()]));
    $this->fresh($monday)?->set('duration_seconds', 60)->save();
    $this->assertRefused(fn () => $this->proposals()->discard([(int) $proposal->id()], $seen));
    $this->assertRefused(fn () => $this->sheet()->discardDay($this->cellKeys('2026-08-03'), 'outdated'));
    self::assertCount(2, $this->liveIds());
  }

  /**
   * A proposal with one entry on Monday and one on Tuesday.
   *
   * @param string $prefix
   *   Sets the source keys apart from those of an earlier proposal.
   *
   * @return array{0: \Drupal\bb_track\Entity\Submission, 1: \Drupal\bb_track\Entity\Worklog, 2: \Drupal\bb_track\Entity\Worklog}
   *   The proposal and its entries.
   */
  private function twoDays(string $prefix = ''): array {
    $proposal = Submission::create(['state' => 'proposed']);
    $proposal->save();
    $rows = [];
    foreach (['monday' => '2026-08-03', 'tuesday' => '2026-08-04'] as $key => $date) {
      $rows[] = $this->container->get('bb_track.activity_input')
        ->input(['work_date' => $date, 'submission_id' => (int) $proposal->id()] + $this->activity($prefix . $key));
    }
    return [$proposal, ...$rows];
  }

  /**
   * The keys of the day's cells.
   *
   * @return list<string>
   *   Cell keys.
   */
  private function cellKeys(string $date): array {
    return array_values(array_filter(
      array_keys($this->sheet()->cells((int) $this->employee->id(), '2026-08-03', NULL)),
      static fn (string $key): bool => str_starts_with($key, $date),
    ));
  }

  /**
   * Digest of the day's entries as the page showed them.
   */
  private function seen(string $date): string {
    $cells = array_intersect_key($this->sheet()->cells((int) $this->employee->id(), '2026-08-03', NULL), array_flip($this->cellKeys($date)));
    return Proposals::digest(array_merge(...array_values($cells)));
  }

  /**
   * Discards a day as the week view does.
   *
   * @return array{ids: list<int>, kept: list<int>, seconds: int}
   *   What Undo needs.
   */
  private function discardDay(string $date): array {
    return $this->sheet()->discardDay($this->cellKeys($date), $this->seen($date));
  }

  /**
   * Saves a day with its values unchanged.
   */
  private function saveDay(string $date): void {
    self::assertSame([], $this->sheet()->save([], $this->cellKeys($date), NULL, $this->seen($date))['errors']);
  }

  /**
   * Discards the whole proposal as it is stored.
   */
  private function discardAll(Submission $proposal): int {
    $ids = [(int) $proposal->id()];
    return $this->proposals()->discard($ids, Proposals::digest($this->proposals()->proposed($ids)));
  }

  /**
   * Asserts that the operation refuses with a reason.
   */
  private function assertRefused(callable $operation): void {
    try {
      $operation();
    }
    catch (\DomainException $error) {
      self::assertNotSame('', $error->getMessage());
      return;
    }
    self::fail('The operation must be refused.');
  }

  /**
   * The proposal service.
   */
  private function proposals(): Proposals {
    return $this->container->get('bb_track.proposals');
  }

  /**
   * The week sheet service.
   */
  private function sheet(): WeekSheet {
    return $this->container->get('bb_track.week_sheet');
  }

  /**
   * The stored state of a submission.
   */
  private function state(Submission $submission): string {
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_track_submission')->loadUnchanged($submission->id());
    self::assertInstanceOf(Submission::class, $stored);
    return $stored->get('state')->value;
  }

  /**
   * The stored entry.
   */
  private function fresh(Worklog $row): ?Worklog {
    $fresh = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->loadUnchanged($row->id());
    return $fresh instanceof Worklog ? $fresh : NULL;
  }

  /**
   * Ids of the employee's live entries.
   *
   * @return list<int>
   *   Ids.
   */
  private function liveIds(): array {
    return array_map('intval', array_values($this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->getQuery()
      ->accessCheck(FALSE)->condition('owner_user_id', $this->employee->id())->condition('voided', 0)->sort('id')->execute()));
  }

  /**
   * An unsaved manual row of the current employee.
   */
  private function manualRow(array $values): Worklog {
    return Worklog::create($values + [
      'owner_user_id' => $this->employee->id(),
      'work_date' => '2026-08-03',
      'timezone' => 'UTC',
      'duration_seconds' => 1800,
      'description' => 'Manual',
      'project_id' => $this->project->id(),
    ]);
  }

  /**
   * Worklog ids the current employee can read.
   *
   * @return list<int|string>
   *   Ids.
   */
  private function visibleWorklogIds(): array {
    return array_values($this->container->get('entity_type.manager')->getStorage('bb_track_worklog')
      ->getQuery()->accessCheck(TRUE)->execute());
  }

}
