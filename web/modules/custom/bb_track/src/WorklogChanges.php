<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_track\Entity\Worklog;
use Drupal\bb_track\Entity\WorklogChange;
use Drupal\bb_track\Form\WorklogFormLayout;

/**
 * Audits changes to a worklog by anyone other than its author.
 */
final class WorklogChanges {

  /**
   * Audited fields.
   */
  public const FIELDS = ['work_date', 'duration_seconds', 'description', 'project_id', 'ticket_id', 'account_id'];

  /**
   * Constructs the service.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * Writes one row per audited field that differs, unless the author saves.
   */
  public function record(Worklog $entry, Worklog $original): void {
    $editor = (int) $this->currentUser->id();
    if ($editor === (int) $entry->getOwnerId()) {
      return;
    }
    $storage = $this->entityTypeManager->getStorage('bb_track_worklog_change');
    foreach (self::FIELDS as $field) {
      $old = $this->display($original, $field);
      $new = $this->display($entry, $field);
      if ($old !== $new) {
        $storage->create([
          'worklog_id' => $entry->id(),
          'editor_id' => $editor,
          'field' => $field,
          'old_value' => $old,
          'new_value' => $new,
        ])->save();
      }
    }
  }

  /**
   * The entry's change rows, newest first; callers check the worklog's access.
   *
   * @return list<\Drupal\bb_track\Entity\WorklogChange>
   *   Rows.
   */
  public function forWorklog(Worklog $entry): array {
    $storage = $this->entityTypeManager->getStorage('bb_track_worklog_change');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('worklog_id', $entry->id())
      ->sort('created', 'DESC')
      ->sort('id', 'DESC')
      ->execute();
    return array_values(array_filter($storage->loadMultiple($ids), static fn($row) => $row instanceof WorklogChange));
  }

  /**
   * Deletes the change rows of these worklogs.
   *
   * @param array<int|string> $worklog_ids
   *   Worklog ids.
   */
  public function deleteFor(array $worklog_ids): void {
    if ($worklog_ids === []) {
      return;
    }
    $storage = $this->entityTypeManager->getStorage('bb_track_worklog_change');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('worklog_id', $worklog_ids, 'IN')->execute();
    $storage->delete($storage->loadMultiple($ids));
  }

  /**
   * A field's value as display text; empty for none.
   */
  private function display(Worklog $entry, string $field): string {
    $item = $entry->get($field);
    return match ($field) {
      'duration_seconds' => WorklogFormLayout::formatDuration((int) $item->value),
      'work_date', 'description' => (string) $item->value,
      default => (string) ($item->entity?->label() ?? ($item->target_id ?? '')),
    };
  }

}
