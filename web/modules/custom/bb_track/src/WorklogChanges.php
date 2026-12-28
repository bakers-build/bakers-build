<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\bb_core\Time\BbDate;
use Drupal\bb_track\Entity\Worklog;
use Drupal\bb_track\Entity\WorklogChange;
use Drupal\bb_track\Form\WorklogFormLayout;

/**
 * Audits changes to a worklog by anyone other than its author.
 */
final class WorklogChanges {

  use StringTranslationTrait;

  /**
   * Audited fields.
   */
  public const FIELDS = [
    'work_date',
    'duration_seconds',
    'description',
    'project_id',
    'ticket_id',
    'account_id',
    'billing_status',
  ];

  /**
   * Constructs the service.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountInterface $currentUser,
    private readonly BbDate $date,
  ) {}

  /**
   * One row per audited field whose stored value differs; none for the author.
   */
  public function record(Worklog $entry, Worklog $original): void {
    $editor = (int) $this->currentUser->id();
    if ($editor === (int) $entry->getOwnerId()) {
      return;
    }
    $storage = $this->entityTypeManager->getStorage('bb_track_worklog_change');
    foreach (self::FIELDS as $field) {
      // Stored values decide; labels such as account names need not be unique.
      $changed = $field === 'billing_status'
        // Only the non-billable switch; billing sheets log their own changes.
        ? $original->isNonBillable() !== $entry->isNonBillable()
        : $original->get($field)->getString() !== $entry->get($field)->getString();
      if ($changed) {
        $storage->create([
          'worklog_id' => $entry->id(),
          'editor_id' => $editor,
          'field' => $field,
          'old_value' => $this->display($original, $field),
          'new_value' => $this->display($entry, $field),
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
   * The "Changes by others" form section, empty without rows.
   *
   * @return array<string, mixed>
   *   A render array keyed `changes`, or none.
   */
  public function section(Worklog $entry): array {
    $rows = $this->forWorklog($entry);
    if ($rows === []) {
      return [];
    }
    $labels = [
      'work_date' => $this->t('Date'),
      'duration_seconds' => $this->t('Duration'),
      'description' => $this->t('Description'),
      'project_id' => $this->t('Project'),
      'ticket_id' => $this->t('Ticket'),
      'account_id' => $this->t('Billing account'),
      'billing_status' => $this->t('Non-billable'),
    ];
    $section = [
      '#type' => 'details',
      '#title' => $this->t('Changes by others'),
      '#open' => TRUE,
      '#weight' => -5,
    ];
    foreach ($rows as $delta => $row) {
      $editor = $row->get('editor_id')->entity;
      $field = (string) $row->get('field')->value;
      $section[$delta] = [
        '#type' => 'container',
        'editor' => $this->text(
          (int) $row->get('editor_id')->target_id === 0 || !$editor ? (string) $this->t('System') : (string) $editor->label(),
          'span',
        ),
        'time' => $this->date->time((int) $row->get('created')->value),
        'change' => $this->text(sprintf(
          '%s: %s → %s',
          $labels[$field] ?? $field,
          $row->get('old_value')->value ?? '',
          $row->get('new_value')->value ?? '',
        ), 'p'),
      ];
    }
    return ['changes' => $section];
  }

  /**
   * A `bb_theme:text` element; the component escapes the text.
   *
   * @return array<string, mixed>
   *   A component render array.
   */
  private function text(string $text, string $tag): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:text',
      '#props' => ['text' => $text, 'as' => $tag, 'size' => 'body'],
    ];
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
      'billing_status' => (string) ($entry->isNonBillable() ? $this->t('Yes') : $this->t('No')),
      'work_date', 'description' => (string) $item->value,
      default => (string) ($item->entity?->label() ?? ($item->target_id ?? '')),
    };
  }

}
