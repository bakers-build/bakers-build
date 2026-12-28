<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_core\Element\Time;
use Drupal\bb_track\Entity\Submission;
use Drupal\bb_track\Entity\Worklog;
use Drupal\bb_track\Form\WorklogFormLayout;

/**
 * Edits the current user's entries of one week cell together.
 *
 * Posted entries are keyed by worklog id, added ones by their new UUID. Errors
 * are keyed the same way, then by field; '' is the entry or the cell itself.
 *
 * @phpstan-type PostedEntry array{version: string, duration: string, description: string, non_billable: bool, removed: bool}
 */
final class WeekCellEditor {

  private const string CHANGED = 'This entry changed. Reload the week.';

  /**
   * Constructs the application service.
   */
  public function __construct(
    private EntityTypeManagerInterface $entities,
    private WorkTimeMutation $mutation,
    private WorkTimeRecords $records,
    private WeekSheet $sheet,
  ) {}

  /**
   * The current user's live entries of the cell, oldest first.
   *
   * @return list<\Drupal\bb_track\Entity\Worklog>
   *   Entries.
   */
  public function entries(WeekSheetCell $cell): array {
    $rows = $this->sheet->stored($cell, $this->records->owner());
    usort($rows, static fn (Worklog $a, Worklog $b): int => (int) $a->id() <=> (int) $b->id());
    return $rows;
  }

  /**
   * Whether the entry is shown but cannot change: billed or approved.
   */
  public static function isLocked(Worklog $entry): bool {
    return $entry->get('state')->value === 'approved'
      || $entry->get('billing_status')->value === 'billed'
      || !$entry->access('update');
  }

  /**
   * The errors apply() would refuse the posted entries with.
   *
   * @param \Drupal\bb_track\WeekSheetCell $cell
   *   The cell.
   * @param array<int|string, PostedEntry> $posted
   *   Every entry the dialog showed or added.
   *
   * @return array<int|string, array<string, string>>
   *   Errors by entry and field.
   */
  public function check(WeekSheetCell $cell, array $posted): array {
    return $this->plan($cell, $posted, NULL)['errors'];
  }

  /**
   * Stores all changes, additions and removals, or nothing.
   *
   * The state stays: a proposed entry is booked by Save week only.
   *
   * @param \Drupal\bb_track\WeekSheetCell $cell
   *   The cell.
   * @param array<int|string, PostedEntry> $posted
   *   Every entry the dialog showed or added.
   * @param int|null $submission_id
   *   The submission the week reviews; an added entry joins it.
   *
   * @return array<int|string, array<string, string>>
   *   Errors by entry and field; when non-empty nothing was written.
   */
  public function apply(WeekSheetCell $cell, array $posted, ?int $submission_id = NULL): array {
    return $this->mutation->run('owner:' . $this->records->owner(), function () use ($cell, $posted, $submission_id): array {
      $plan = $this->plan($cell, $posted, $this->ownSubmission($submission_id));
      if ($plan['errors'] !== []) {
        return $plan['errors'];
      }
      foreach ($plan['save'] as $row) {
        if ($row->isNew() && $row->get('submission_id')->target_id) {
          $this->sheet->join([[$row, (int) $row->get('duration_seconds')->value]], TRUE);
          continue;
        }
        $row->save();
      }
      // Last: without its last proposed entry the proposal would close first.
      $this->entities->getStorage('bb_track_worklog')->delete($plan['delete']);
      return [];
    });
  }

  /**
   * Checks every posted entry against the stored cell.
   *
   * @param \Drupal\bb_track\WeekSheetCell $cell
   *   The cell.
   * @param array<int|string, PostedEntry> $posted
   *   Posted entries.
   * @param int|null $submission_id
   *   The submission added entries join.
   *
   * @return array{errors: array<int|string, array<string, string>>, save: list<\Drupal\bb_track\Entity\Worklog>, delete: list<\Drupal\bb_track\Entity\Worklog>}
   *   Errors, or the entries to write.
   */
  private function plan(WeekSheetCell $cell, array $posted, ?int $submission_id): array {
    WorkTimeRules::date($cell->date);
    $plan = ['errors' => [], 'save' => [], 'delete' => []];
    $stored = [];
    foreach ($this->entries($cell) as $row) {
      // An added entry is posted by its UUID, also when the post repeats.
      $stored[isset($posted[$row->uuid()]) ? $row->uuid() : (int) $row->id()] = $row;
    }
    if (array_diff_key($stored, $posted) !== []) {
      $plan['errors'][''][''] = 'Another entry was added to this day. Reload the week.';
    }
    foreach ($posted as $key => $values) {
      $row = $stored[$key] ?? NULL;
      $errors = $row === NULL ? self::missingErrors($key, $values) : self::storedErrors($row, $values);
      if ($errors !== []) {
        $plan['errors'][$key] = $errors;
        continue;
      }
      if ($values['removed']) {
        $plan['delete'] = [...$plan['delete'], ...array_filter([$row])];
        continue;
      }
      try {
        $changed = $row === NULL ? $this->added($cell, (string) $key, $submission_id) : clone $row;
        $plan['save'] = [...$plan['save'], ...array_filter([self::changed($changed, $values)])];
      }
      catch (\DomainException $error) {
        $plan['errors'][$key][''] = $error->getMessage();
      }
    }
    return $plan;
  }

  /**
   * The entry with the posted values, or NULL when there is nothing to store.
   *
   * @param \Drupal\bb_track\Entity\Worklog $entry
   *   A copy of the stored entry, or an added one.
   * @param PostedEntry $values
   *   Posted values.
   */
  private static function changed(Worklog $entry, array $values): ?Worklog {
    if (!$entry->isNew() && self::isUnchanged($entry, $values)) {
      return NULL;
    }
    return $entry->set('duration_seconds', WorklogFormLayout::parseDuration($values['duration']))
      ->set('description', trim($values['description']))
      ->setNonBillable($values['non_billable']);
  }

  /**
   * Why a posted entry the cell does not have cannot be stored.
   *
   * @param int|string $key
   *   Worklog id or new UUID.
   * @param PostedEntry $values
   *   Posted values.
   *
   * @return array<string, string>
   *   Messages by field.
   */
  private static function missingErrors(int|string $key, array $values): array {
    if ($values['removed']) {
      // Gone already: a repeated post.
      return [];
    }
    return is_int($key) ? ['' => self::CHANGED] : self::fieldErrors($values, NULL);
  }

  /**
   * Why a stored entry cannot take the posted values.
   *
   * @param \Drupal\bb_track\Entity\Worklog $row
   *   The stored entry.
   * @param PostedEntry $values
   *   Posted values.
   *
   * @return array<string, string>
   *   Messages by field.
   */
  private static function storedErrors(Worklog $row, array $values): array {
    if ($values['removed']) {
      $refused = self::isLocked($row) || !$row->access('delete');
      return array_filter([
        '' => $refused ? 'This entry can no longer be changed.' : ($row->version() === $values['version'] ? '' : self::CHANGED),
      ]);
    }
    if (self::isUnchanged($row, $values)) {
      return [];
    }
    return !self::isLocked($row) && $row->version() === $values['version'] ? self::fieldErrors($values, $row) : ['' => self::CHANGED];
  }

  /**
   * Messages for the typed values.
   *
   * @param PostedEntry $values
   *   Posted values.
   * @param \Drupal\bb_track\Entity\Worklog|null $row
   *   The stored entry, or NULL for an added one.
   *
   * @return array<string, string>
   *   Messages by field.
   */
  private static function fieldErrors(array $values, ?Worklog $row): array {
    $errors = array_filter([
      'duration' => WorklogFormLayout::parseDuration($values['duration']) === NULL ? (string) WorkTimeRules::durationError($values['duration']) : '',
      'description' => (string) WorkTimeRules::descriptionError($values['description']),
    ]);
    try {
      $copy = $row === NULL ? NULL : clone $row;
      $copy?->setNonBillable($values['non_billable']);
    }
    catch (\DomainException $error) {
      $errors['non_billable'] = $error->getMessage();
    }
    return $errors;
  }

  /**
   * Whether the entry already stores the posted values, as the dialog shows it.
   *
   * @param \Drupal\bb_track\Entity\Worklog $row
   *   The stored entry.
   * @param PostedEntry $values
   *   Posted values.
   */
  private static function isUnchanged(Worklog $row, array $values): bool {
    // Browsers post line breaks as CRLF.
    $text = static fn (?string $value): string => trim(str_replace("\r\n", "\n", (string) $value));
    return WorklogFormLayout::formatDuration((int) $row->get('duration_seconds')->value) === Time::normalize($values['duration'])
      && $text($row->get('description')->value) === $text($values['description'])
      && $row->isNonBillable() === $values['non_billable'];
  }

  /**
   * A new entry of the cell, by the rule of a typed cell.
   */
  private function added(WeekSheetCell $cell, string $uuid, ?int $submission_id): Worklog {
    if (!Uuid::isValid($uuid) || $this->entities->getStorage('bb_track_worklog')->loadByProperties(['uuid' => $uuid]) !== []) {
      throw new \DomainException('The time entry could not be saved. Try again.');
    }
    return $this->sheet->newRow($cell, $this->records->owner(), $submission_id)->set('uuid', $uuid);
  }

  /**
   * The submission's id when it is the current user's own.
   */
  private function ownSubmission(?int $id): ?int {
    $submission = $id === NULL ? NULL : $this->entities->getStorage('bb_track_submission')->load($id);
    return $submission instanceof Submission && (int) $submission->getOwnerId() === $this->records->owner() ? $id : NULL;
  }

}
