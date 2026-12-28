<?php

declare(strict_types=1);

namespace Drupal\bb_track\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Template\Attribute;
use Drupal\bb_track\ProposalFacts;
use Drupal\bb_track\Proposals;
use Drupal\bb_track\WeekSheet;
use Drupal\bb_track\WeekSheetCell;
use Drupal\bb_track\WorklogSelection;

/**
 * Save, Discard and Undo of one proposed day in the week form.
 *
 * Leaves its outcome in the form state: `day_result` for the card, `undo` for
 * the toast, `cell_errors` for the grid and `day_submissions`, the proposals
 * it touched.
 */
final class WeekDayActions {

  use StringTranslationTrait;

  /**
   * Names of the day buttons, which the table draws and Drupal does not know.
   */
  public const array BUTTONS = ['save_day', 'discard_day', 'undo_day'];

  /**
   * Constructs the actions.
   */
  public function __construct(
    private WeekSheet $sheet,
    private Proposals $proposals,
    private MessengerInterface $messenger,
    private LoggerChannelFactoryInterface $loggers,
  ) {}

  /**
   * A date as "Mon 14".
   */
  public static function label(string $date): string {
    return (new \DateTimeImmutable($date))->format('D d');
  }

  /**
   * The entries the grid shows on a day.
   *
   * @param array<string, array<string, list<\Drupal\bb_track\Entity\Worklog>>> $rows
   *   Grid rows.
   * @param string $date
   *   Y-m-d.
   *
   * @return list<\Drupal\bb_track\Entity\Worklog>
   *   Entries.
   */
  public static function entries(array $rows, string $date): array {
    return array_merge(...array_values(array_map(static fn (array $days): array => $days[$date] ?? [], $rows)));
  }

  /**
   * Save and Discard of a day with proposed time.
   *
   * @return list<array<string, string>>
   *   Action cells of bb_theme:table.
   */
  public function buttons(string $date): array {
    $day = ['@day' => self::label($date)];
    $button = ['kind' => 'action', 'type' => 'submit', 'value' => $date];
    return [
      $button + [
        'label' => (string) $this->t('Save'),
        'aria_label' => (string) $this->t('Save @day', $day),
        'variant' => 'primary',
        'name' => 'save_day',
      ],
      $button + [
        'label' => (string) $this->t('Discard'),
        'aria_label' => (string) $this->t('Discard @day', $day),
        'variant' => 'neutral',
        'name' => 'discard_day',
      ],
    ];
  }

  /**
   * The message on the discarded day with its Undo button.
   *
   * @param array{date: string, ids: list<int>, seconds: int} $undo
   *   The discarded day.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function toast(array $undo): array {
    $day = self::label($undo['date']);
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:toast',
      '#props' => [
        'message' => (string) $this->formatPlural(count($undo['ids']), '@day discarded · 1 proposed entry, @total h', '@day discarded · @count proposed entries, @total h', [
          '@day' => $day,
          '@total' => WorklogFormLayout::formatDuration($undo['seconds']),
        ]),
      ],
      '#slots' => [
        'action' => [
          '#type' => 'component',
          '#component' => 'bb_theme:button',
          '#props' => [
            'variant' => 'neutral',
            'type' => 'submit',
            'label' => (string) $this->t('Undo'),
            'aria_label' => (string) $this->t('Undo discarding @day', ['@day' => $day]),
            'attributes' => new Attribute(['name' => 'undo_day', 'value' => $undo['date']]),
          ],
        ],
      ],
    ];
  }

  /**
   * Runs a day's action and has the week shown again with all typed values.
   *
   * The page is rebuilt instead of redirected: a redirect would lose what the
   * reader typed on the other days.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Form state.
   * @param string $button
   *   One of self::BUTTONS.
   * @param \Drupal\bb_track\WorklogSelection $selection
   *   The own week.
   * @param string $added
   *   The address's `rows` value.
   * @param list<\Drupal\bb_track\WeekSheetCell> $cells
   *   The posted cells.
   */
  public function run(FormStateInterface $form_state, string $button, WorklogSelection $selection, string $added, array $cells): void {
    $form_state->setRebuild();
    $form_state->set('cell_errors', []);
    $input = $form_state->getUserInput();
    $date = $input[$button];
    $seen = (string) ($input['seen'][$date] ?? '');
    $rows = $this->sheet->rows($selection, $added);
    $shown = array_map(static fn (string $row): string => $date . ':' . $row, array_keys(array_filter($rows, static fn (array $days): bool => isset($days[$date]))));
    $touched = Proposals::submissionIds(self::entries($rows, $date));
    $before = $form_state->get('day_submissions') ?? [];
    $form_state->set('day_submissions', array_values(array_unique([...$before, ...$touched])));
    try {
      match ($button) {
        'save_day' => $this->save($form_state, $date, $selection, $added, $this->sheet->save(
          array_values(array_filter($cells, static fn (WeekSheetCell $cell): bool => $cell->date === $date)),
          $shown,
          $selection->submission['id'] ?? NULL,
          $seen,
        )),
        'discard_day' => $form_state->set('undo', ['date' => $date] + $this->sheet->discardDay($shown, $seen)),
        'undo_day' => $this->undo($form_state, $date),
      };
    }
    catch (\DomainException $error) {
      // Refused as outdated: the day falls through to show what is stored.
      $this->messenger->addError($error->getMessage());
    }
    catch (\Throwable $error) {
      $this->loggers->get('bb_track')->error('Day action failed: @message', ['@message' => $error->getMessage()]);
      $this->messenger->addError($this->t('The day could not be changed. Nothing was changed.'));
      return;
    }
    if ($form_state->get('cell_errors') === []) {
      // The day now shows what is stored; other days keep what was typed.
      $input['cells'] = array_filter((array) ($input['cells'] ?? []), static fn (int|string $key): bool => !str_starts_with((string) $key, $date . ':'), ARRAY_FILTER_USE_KEY);
      $form_state->setUserInput($input);
    }
  }

  /**
   * States what a day save recorded, or marks its refused cells.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Form state.
   * @param string $date
   *   Y-m-d.
   * @param \Drupal\bb_track\WorklogSelection $selection
   *   The own week.
   * @param string $added
   *   The address's `rows` value.
   * @param array{errors: array<string, string>, changed: int, recorded: int} $result
   *   What WeekSheet::save() returned.
   */
  private function save(FormStateInterface $form_state, string $date, WorklogSelection $selection, string $added, array $result): void {
    if ($result['errors'] !== []) {
      $form_state->set('cell_errors', $result['errors']);
      return;
    }
    $rows = $this->sheet->rows($selection, $added);
    $entries = self::entries($rows, $date);
    $text = (string) $this->formatPlural(count($entries), '@day saved: 1 entry, @total h are recorded.', '@day saved: @count entries, @total h are recorded.', [
      '@day' => self::label($date),
      '@total' => ProposalFacts::hours($entries),
    ]);
    // Shown on another day, or in another week of the same proposal.
    if (array_filter($this->sheet->totals($selection->weekStart, $rows)['proposed']) !== []
      || $this->proposals->proposed($form_state->get('day_submissions')) !== []) {
      $text .= ' ' . $this->t('The rest stays proposed.');
    }
    $form_state->set('day_result', $text);
  }

  /**
   * Brings the entries of the day discarded last back into the proposal.
   */
  private function undo(FormStateInterface $form_state, string $date): void {
    $undo = $form_state->get('undo');
    if (($undo['date'] ?? NULL) !== $date) {
      throw new \DomainException('This day can no longer be restored. Nothing was changed.');
    }
    $this->proposals->restore($undo);
    $form_state->set('undo', NULL);
    $this->messenger->addStatus($this->t('@day is proposed again.', ['@day' => self::label($date)]));
  }

}
