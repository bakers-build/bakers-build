<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Form\FormState;
use Drupal\Tests\bb_track\Kernel\Tool\TimeToolTestBase;
use Drupal\bb_core\Account\UnknownUser;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Entity\Submission;
use Drupal\bb_track\Entity\Worklog;
use Drupal\bb_track\Form\WorklogDeleteForm;
use Drupal\bb_track\Form\WorklogForm;
use Drupal\bb_track\WeekSheetCell;
use Drupal\tool\FormattedToolResultInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Billed time is locked in every write path; draft members stay editable.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class BillingLockTest extends TimeToolTestBase {

  use BillingSheetFixtureTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_track_billing_sheet');
  }

  /**
   * Form, delete form, week sheet and both tools refuse a billed row.
   */
  public function testEveryWritePathRefusesBilledRow(): void {
    $entry = $this->ownWorklog('2026-08-04');
    $sheet = $this->billedSheet();
    $before = $this->stored($entry);

    $edit = new FormState();
    $edit->setValues([
      'work_date' => '2026-08-05',
      'duration' => '2:00',
      'project' => 'Work (' . $this->project->id() . ')',
      'description' => 'Changed',
      'expected_version' => $entry->version(),
      'op' => 'Save',
    ]);
    $this->container->get('form_builder')->submitForm(WorklogForm::class, $edit, $entry);
    self::assertSame($before, $this->stored($entry), 'Edit form');

    $delete = new FormState();
    $delete->setValues(['expected_version' => $entry->version(), 'op' => 'Confirm']);
    $this->container->get('form_builder')->submitForm(WorklogDeleteForm::class, $delete, $entry);
    self::assertSame($before, $this->stored($entry), 'Delete form');

    $cell = new WeekSheetCell('2026-08-04', (int) $this->project->id(), NULL, '2:00', (int) $entry->id(), $entry->version());
    $this->assertBilledRefusal(fn() => $this->container->get('bb_track.week_sheet')->save([$cell]));
    self::assertSame($before, $this->stored($entry), 'Week sheet');

    $this->assertFailure($this->update($entry, ['description' => 'Changed']), 'Billed time cannot change.');
    self::assertSame($before, $this->stored($entry), 'Update tool');
    $this->assertFailure($this->remove($entry), 'Billed time cannot change.');
    self::assertSame($before, $this->stored($entry), 'Delete tool');

    // Storage itself refuses, below every access check.
    $fresh = $this->load($entry);
    $this->assertBilledRefusal(fn() => $fresh->set('description', 'Changed')->save());
    $this->assertBilledRefusal(fn() => $this->load($entry)->delete());
    $flagged = $this->load($entry)->set('description', 'Changed')->set('billing_sheet_id', NULL);
    $flagged->billingTransition = TRUE;
    $this->assertBilledRefusal(fn() => $flagged->save());
    self::assertSame($before, $this->stored($entry), 'Storage');
    self::assertSame([(int) $entry->id()], $this->members($sheet));
  }

  /**
   * Billed time of a deleted account moves to the unknown user, still billed.
   */
  public function testBilledRowMovesToUnknownUser(): void {
    $entry = $this->ownWorklog('2026-08-04');
    $sheet = $this->billedSheet();
    $before = $this->load($entry)->toArray();
    $unknown = $this->container->get(UnknownUser::class);

    $unknown->takeOver((int) $entry->get('owner_user_id')->target_id);

    $after = $this->load($entry)->toArray();
    self::assertSame((int) $unknown->ensure()->id(), (int) $after['owner_user_id'][0]['target_id']);
    self::assertSame(array_diff_key($before, ['owner_user_id' => 1]), array_diff_key($after, ['owner_user_id' => 1]));
    self::assertSame([(int) $entry->id()], $this->members($sheet));
  }

  /**
   * A booked row of a still open proposal cannot be saved again once billed.
   */
  public function testProposalSaveRefusesBilledRow(): void {
    $proposal = Submission::create(['state' => 'proposed']);
    $proposal->save();
    $rows = [];
    foreach (['2026-08-03', '2026-08-04'] as $date) {
      $input = ['work_date' => $date, 'submission_id' => (int) $proposal->id()] + $this->activity('lock-' . $date);
      $rows[] = $this->container->get('bb_track.activity_input')->input($input);
    }
    $booked = $rows[0];
    $cell = new WeekSheetCell('2026-08-03', (int) $this->project->id(), NULL, '2:00', (int) $booked->id(), $booked->version());
    self::assertSame([], $this->container->get('bb_track.week_sheet')->save([$cell])['errors']);
    self::assertSame('recorded', $this->load($booked)->get('state')->value);
    $this->billedSheet();
    $before = $this->stored($booked);

    $changes = $versions = [];
    foreach ($rows as $row) {
      $row = $this->load($row);
      $changes[(int) $row->id()] = [
        'duration_seconds' => 4500,
        'description' => 'Reviewed',
        'project_id' => (int) $this->project->id(),
        'ticket_id' => NULL,
      ];
      $versions[(int) $row->id()] = $row->version();
    }
    $this->assertBilledRefusal(fn() => $this->container->get('bb_track.proposals')->save($proposal, $changes, $versions));
    self::assertSame($before, $this->stored($booked));
  }

  /**
   * A stale draft sheet in the memory cache does not hide a concurrent bill.
   */
  public function testGuardReadsTheSheetStateFresh(): void {
    $entry = $this->ownWorklog('2026-08-04');
    $draft = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_track_billing_sheet');
    $stale = $storage->loadUnchanged($draft->id());
    $this->sheets()->bill($draft, 'INV-1');
    // Another request billed; this one still holds the draft in its cache.
    $this->container->get('entity.memory_cache')->set('values:bb_track_billing_sheet:' . $draft->id(), $stale);
    $before = $this->stored($entry);
    $this->assertBilledRefusal(fn() => $this->load($entry)->set('description', 'Changed')->save());
    self::assertSame($before, $this->stored($entry));
  }

  /**
   * Access denies update and delete on a billed row, tied to the sheet.
   */
  public function testAccessDeniesBilledRows(): void {
    $entry = $this->ownWorklog('2026-08-04');
    $draft = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    $handler = $this->container->get('entity_type.manager')->getAccessControlHandler('bb_track_worklog');
    $handler->resetCache();
    self::assertTrue($this->load($entry)->access('update'), 'A draft member stays editable.');
    self::assertContains('bb_track_billing_sheet:' . $draft->id(), $this->access($entry, 'update')->getCacheTags());

    $this->sheets()->bill($draft, 'INV-1');
    $handler->resetCache();
    foreach (['update', 'delete'] as $operation) {
      $result = $this->access($entry, $operation);
      self::assertFalse($result->isAllowed(), $operation);
      self::assertContains('bb_track_billing_sheet:' . $draft->id(), $result->getCacheTags());
    }
    self::assertTrue($this->load($entry)->access('view'));
  }

  /**
   * A draft member is edited and deleted as usual; membership is guarded.
   */
  public function testDraftMemberStaysEditable(): void {
    $entry = $this->ownWorklog('2026-08-04');
    $gone = $this->ownWorklog('2026-08-05');
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);

    $updated = $this->outputs($this->update($entry, ['description' => 'Refined']));
    self::assertSame('Refined', $updated['description']);
    $this->outputs($this->remove($gone));
    self::assertSame([(int) $entry->id()], $this->members($sheet));

    $loose = $this->load($entry)->set('billing_sheet_id', NULL);
    $this->assertRefusal('Billing sheet membership', fn() => $loose->save());
    $foreign = $this->ownWorklog('2026-08-06');
    $joined = $this->load($foreign)->set('billing_sheet_id', $sheet->id());
    $this->assertRefusal('Billing sheet membership', fn() => $joined->save());
    self::assertSame([(int) $entry->id()], $this->members($sheet));
  }

  /**
   * Moving a draft member to another account drops it from the draft.
   */
  public function testAccountChangeDropsTheDraftMember(): void {
    $entry = $this->ownWorklog('2026-08-04');
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    $other = $this->container->get('bb_track.assignments')->saveAccount((int) $this->project->id(), ['name' => 'Support']);
    $updated = $this->outputs($this->update($entry, ['account' => $other->uuid()]));
    self::assertSame($other->uuid(), $updated['account']);
    self::assertSame([], $this->members($sheet));
    self::assertTrue($this->load($entry)->get('billing_sheet_id')->isEmpty());
  }

  /**
   * Voiding a billed sheet unlocks its worklogs.
   */
  public function testVoidUnlocks(): void {
    $entry = $this->ownWorklog('2026-08-04');
    $sheet = $this->billedSheet();
    $this->sheets()->void($sheet);
    $this->container->get('entity_type.manager')->getAccessControlHandler('bb_track_worklog')->resetCache();
    self::assertTrue($this->load($entry)->access('update'));
    $updated = $this->outputs($this->update($entry, ['description' => 'After void']));
    self::assertSame('After void', $updated['description']);
  }

  /**
   * A recorded hour of the current employee on the fixture account.
   */
  private function ownWorklog(string $date): Worklog {
    return $this->worklog($date, ['owner' => $this->employee->id()]);
  }

  /**
   * A billed sheet over all open August worklogs of the fixture account.
   */
  private function billedSheet(): BillingSheet {
    return $this->sheets()->bill($this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL), 'INV-1');
  }

  /**
   * Runs bakers_worklog_update on the stored version.
   *
   * @param \Drupal\bb_track\Entity\Worklog $entry
   *   The worklog.
   * @param array<string, mixed> $values
   *   The changed fields.
   */
  private function update(Worklog $entry, array $values): FormattedToolResultInterface {
    return $this->runTool('bakers_worklog_update', $this->reference($entry) + $values);
  }

  /**
   * Runs bakers_worklog_delete on the stored version.
   */
  private function remove(Worklog $entry): FormattedToolResultInterface {
    return $this->runTool('bakers_worklog_delete', $this->reference($entry));
  }

  /**
   * The tool input naming the worklog at its stored version.
   *
   * @return array{worklog: string, version: string}
   *   The input.
   */
  private function reference(Worklog $entry): array {
    return ['worklog' => (string) $entry->uuid(), 'version' => $this->load($entry)->version()];
  }

  /**
   * The current user's access result on the stored worklog.
   */
  private function access(Worklog $entry, string $operation): AccessResult {
    $result = $this->load($entry)->access($operation, NULL, TRUE);
    self::assertInstanceOf(AccessResult::class, $result);
    return $result;
  }

  /**
   * The worklog freshly loaded.
   */
  private function load(Worklog $entry): Worklog {
    $fresh = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->loadUnchanged($entry->id());
    assert($fresh instanceof Worklog);
    return $fresh;
  }

  /**
   * The stored row's values, or NULL when it is gone.
   *
   * @return array<string, mixed>|null
   *   The values.
   */
  private function stored(Worklog $entry): ?array {
    $fresh = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->loadUnchanged($entry->id());
    return $fresh instanceof Worklog ? $fresh->toArray() : NULL;
  }

  /**
   * Asserts the call is refused as billed time.
   */
  private function assertBilledRefusal(callable $call): void {
    $this->assertRefusal('Billed time cannot change.', $call);
  }

  /**
   * Asserts the call throws a domain refusal with the message.
   */
  private function assertRefusal(string $message, callable $call): void {
    try {
      $call();
      self::fail("Not refused: $message");
    }
    catch (\DomainException $error) {
      self::assertStringContainsString($message, $error->getMessage());
    }
  }

}
