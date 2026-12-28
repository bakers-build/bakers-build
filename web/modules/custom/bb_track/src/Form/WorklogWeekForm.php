<?php

declare(strict_types=1);

namespace Drupal\bb_track\Form;

use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Url;
use Drupal\bb_track\Entity\Submission;
use Drupal\bb_track\Entity\Worklog;
use Drupal\bb_track\Proposals;
use Drupal\bb_track\WeekRowLabels;
use Drupal\bb_track\WeekSheet;
use Drupal\bb_track\WeekSheetCell;
use Drupal\bb_track\WorkTimeSettings;
use Drupal\bb_track\WorklogCalendar;
use Drupal\bb_track\WorklogSelection;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The employee's week as an editable timesheet: one row per project/ticket.
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
final class WorklogWeekForm extends FormBase {

  /**
   * Week reads and the all-or-nothing save.
   */
  protected WeekSheet $sheet;

  /**
   * Save, Discard and Undo of one day.
   */
  protected WeekDayActions $dayActions;

  /**
   * The viewer's timezone.
   */
  protected WorklogCalendar $calendar;

  /**
   * The viewer's schedule.
   */
  protected WorkTimeSettings $settings;

  /**
   * Names the rows.
   */
  protected WeekRowLabels $labels;

  /**
   * Renders the two-line refusal.
   */
  protected RendererInterface $renderer;

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = new static();
    $form->sheet = $container->get('bb_track.week_sheet');
    $form->dayActions = $container->get('bb_track.week_day_actions');
    $form->calendar = $container->get('bb_track.worklog_calendar');
    $form->settings = $container->get('bb_track.settings');
    $form->labels = $container->get('bb_track.week_row_labels');
    $form->renderer = $container->get('renderer');
    $form->entityTypeManager = $container->get('entity_type.manager');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_track_week_form';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Form state.
   * @param \Drupal\bb_track\WorklogSelection|null $selection
   *   The own week.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?WorklogSelection $selection = NULL): array {
    if (!$selection instanceof WorklogSelection || !$selection->isOwn()) {
      return $form;
    }
    $form_state->set('selection', $selection);
    $form['#attributes']['data-hx-boost'] = 'false';
    $form['#attributes']['autocomplete'] = 'off';
    $form['default'] = [
      // Enter in a cell presses the first submit button: not the first day's.
      '#type' => 'submit',
      '#value' => $this->t('Save week'),
      '#name' => 'save',
      '#attributes' => ['hidden' => TRUE],
    ];
    $rows = $this->shownRows($selection);
    $totals = $this->sheet->totals($selection->weekStart, $rows);
    $weekdays = $this->settings->weekdays();
    $schedule = $weekdays === NULL ? NULL : array_combine(array_keys($totals['recorded']), $weekdays);
    $reviewing = array_sum($totals['proposed']) > 0 || $this->openProposal($selection);
    $form['sheet'] = [
      '#type' => 'component',
      '#component' => 'bb_theme:table',
      '#attached' => ['library' => ['core/drupal.htmx', 'core/components.bb_theme--option_picker']],
      '#props' => [
        'variant' => '',
        'live_sums' => TRUE,
        'row_height' => 'md',
        'columns' => $this->columns($totals, $schedule),
        'rows' => [
          ...$this->entryRows($selection, $rows, $schedule, $reviewing, $form_state),
          $this->addRow($selection),
          ...$this->sumRows($totals, $schedule, $reviewing),
        ],
      ],
    ];
    foreach (array_keys(array_filter($totals['proposed'])) as $date) {
      $form['seen'][$date] = [
        '#type' => 'hidden',
        '#name' => "seen[$date]",
        '#value' => Proposals::digest(WeekDayActions::entries($rows, $date)),
      ];
    }
    if ($form_state->get('undo') !== NULL) {
      $form['undo'] = $this->dayActions->toast($form_state->get('undo'));
    }
    // For the card above the form.
    $form['#day_result'] = $form_state->get('day_result');
    $form['#day_submissions'] = $form_state->get('day_submissions') ?? [];
    $form['actions'] = [
      '#type' => 'actions',
      '#theme_wrappers' => ['container__form_actions'],
      'save' => [
        '#type' => 'submit',
        '#value' => $this->t('Save week'),
        '#bb_variant' => 'primary',
        '#theme_wrappers' => ['input__submit__bb_button'],
        '#name' => 'save',
      ],
    ];
    // A second click while the first post runs does not post the grid again.
    $form['#attributes']['x-data'] = '{ sent: false }';
    $form['#attributes']['x-on:submit'] = 'if (sent) { $event.preventDefault() } sent = true';
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  /**
   * A plain address and the htmx attributes that open it in the dialog.
   *
   * @return array{url: string, hx: array<string, string>}
   *   The no-JavaScript href and the dialog trigger.
   */
  private function dialogLink(Url $url, string $destination): array {
    $query = ['destination' => $destination] + ($url->getOption('query') ?? []);
    return [
      'url' => (clone $url)->setOption('query', $query)->toString(),
      'hx' => [
        // The island dialog format, as on the calendar's Record time.
        'get' => (clone $url)->setOption('query', $query + ['_wrapper_format' => 'island_dialog'])->toString(),
        'target' => '#bakers-overlay',
        'select' => 'dialog:not(dialog dialog)',
        'swap' => 'innerHTML',
      ],
    ];
  }

  /**
   * The week's own address, added rows included.
   */
  private function weekAddress(WorklogSelection $selection): string {
    $query = $selection->query();
    $rows = $this->getRequest()->query->get('rows');
    if (is_string($rows) && $rows !== '') {
      $query['rows'] = $rows;
    }
    return Url::fromRoute('<current>', [], ['query' => $query])->toString();
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $input = $form_state->getUserInput();
    $form_state->set('day_result', NULL);
    $cells = $this->postedCells($form_state);
    $button = array_find(WeekDayActions::BUTTONS, static fn (string $name): bool => is_string($input[$name] ?? NULL));
    $selection = $form_state->get('selection');
    if ($button !== NULL && $selection instanceof WorklogSelection) {
      $this->dayActions->run($form_state, $button, $selection, (string) $this->getRequest()->query->get('rows', ''), $cells);
      $refused = count($form_state->get('cell_errors'));
      if ($refused > 0) {
        $this->messenger()->addError($this->refusal($refused, $input[$button]));
      }
      return;
    }
    try {
      $result = $selection instanceof WorklogSelection
        ? $this->sheet->save($cells, $this->shownCells($selection), $selection->submission['id'] ?? NULL)
        : $this->sheet->save($cells);
    }
    catch (\Throwable $error) {
      $this->logger('bb_track')->error('Week save failed: @message', ['@message' => $error->getMessage()]);
      $this->messenger()->addError($this->t('The week could not be saved. Nothing was changed.'));
      $form_state->setRebuild();
      return;
    }
    if ($result['errors'] !== []) {
      $form_state->set('cell_errors', $result['errors']);
      $this->messenger()->addError($this->refusal(count($result['errors'])));
      $form_state->setRebuild();
      return;
    }
    $form_state->set('cell_errors', []);
    $this->messenger()->addStatus($this->t('Week saved: @changes, @recorded.', [
      '@changes' => $this->formatPlural($result['changed'], '1 change', '@count changes'),
      '@recorded' => $this->formatPlural($result['recorded'], '1 proposed entry recorded', '@count proposed entries recorded'),
    ]));
    if ($selection instanceof WorklogSelection) {
      $form_state->setRedirectUrl(Url::fromRoute('<current>', [], ['query' => $selection->query()]));
    }
  }

  /**
   * The posted grid cells.
   *
   * @return list<\Drupal\bb_track\WeekSheetCell>
   *   Cells with a well-formed key.
   */
  private function postedCells(FormStateInterface $form_state): array {
    $cells = [];
    foreach ((array) ($form_state->getUserInput()['cells'] ?? []) as $key => $cell) {
      $parsed = $this->cell((string) $key, is_array($cell) ? $cell : []);
      if ($parsed instanceof WeekSheetCell) {
        $cells[] = $parsed;
      }
    }
    return $cells;
  }

  /**
   * The refusal: what happened, then how many cells and what stays.
   *
   * @param int $cells
   *   Refused cells.
   * @param string|null $date
   *   The refused day, or NULL for the week.
   */
  private function refusal(int $cells, ?string $date = NULL): MarkupInterface {
    $lines = [
      [
        'text' => (string) ($date === NULL
          ? $this->t('The week was not saved. Correct the marked cells; nothing was changed.')
          : $this->t('@day was not saved. Correct the marked cells; nothing was changed.', ['@day' => WeekDayActions::label($date)])),
        'tone' => 'strong',
      ],
      [
        'text' => (string) $this->formatPlural($cells, '1 cell · your other changes are kept in the form until you save again.', '@count cells · your other changes are kept in the form until you save again.'),
        'size' => 'meta',
        'tone' => 'light',
      ],
    ];
    $build = array_map(static fn (array $props): array => [
      '#type' => 'component',
      '#component' => 'bb_theme:text',
      '#props' => $props,
    ], $lines);
    return $this->renderer->renderInIsolation($build);
  }

  /**
   * A submitted cell, or NULL for a malformed key.
   *
   * @param string $key
   *   The "date:project:ticket" cell key.
   * @param array<string, mixed> $cell
   *   Submitted duration, entry and version.
   */
  private function cell(string $key, array $cell): ?WeekSheetCell {
    if (!preg_match('/^(\d{4}-\d{2}-\d{2}):([1-9]\d*):(\d+)$/', $key, $match)) {
      return NULL;
    }
    $entry = (string) ($cell['entry'] ?? '');
    return new WeekSheetCell(
      $match[1],
      (int) $match[2],
      (int) $match[3] === 0 ? NULL : (int) $match[3],
      trim((string) ($cell['duration'] ?? '')),
      ctype_digit($entry) ? (int) $entry : NULL,
      isset($cell['version']) ? (string) $cell['version'] : NULL,
    );
  }

  /**
   * The grid's rows, added ones included.
   *
   * @return array<string, array<string, list<\Drupal\bb_track\Entity\Worklog>>>
   *   Day cells keyed by "project:ticket", then by date.
   */
  private function shownRows(WorklogSelection $selection): array {
    return $this->sheet->rows($selection, (string) $this->getRequest()->query->get('rows', ''));
  }

  /**
   * Keys of the stored cells the grid shows under the active filters.
   *
   * @return list<string>
   *   "date:project:ticket" keys.
   */
  private function shownCells(WorklogSelection $selection): array {
    $keys = [];
    foreach ($this->shownRows($selection) as $row_key => $days) {
      foreach (array_keys($days) as $date) {
        $keys[] = $date . ':' . $row_key;
      }
    }
    return $keys;
  }

  /**
   * Table columns: the row label, seven days and the row total.
   *
   * @param array{recorded: array<string, int>, proposed: array<string, int>} $totals
   *   Seconds per Y-m-d day.
   * @param array<string, int>|null $schedule
   *   Scheduled seconds per day, NULL without a saved schedule.
   *
   * @return list<array<string, mixed>>
   *   Columns.
   */
  private function columns(array $totals, ?array $schedule): array {
    $today = (new \DateTimeImmutable('now', $this->calendar->timezone($this->currentUser())))->format('Y-m-d');
    $columns = [['key' => 'label', 'label' => (string) $this->t('Project and ticket'), 'row_header' => TRUE]];
    foreach ($totals['recorded'] as $date => $recorded) {
      $proposed = $totals['proposed'][$date];
      $sum = $this->sum('day:' . $date, $recorded + $proposed, ($schedule[$date] ?? NULL) === 0);
      $column = [
        'key' => $date,
        'label' => WeekDayActions::label($date),
        'num' => TRUE,
        'sublabel' => $sum['value'],
      ] + array_diff_key($sum, ['value' => TRUE]);
      if (($schedule[$date] ?? 0) > 0) {
        $column['sublabel_note'] = (string) $this->t('of @hours', ['@hours' => WorklogFormLayout::formatDuration($schedule[$date])]);
      }
      if ($proposed > 0) {
        $column += [
          'note_value' => WorklogFormLayout::formatDuration($proposed),
          'note_sum' => 'proposed:' . $date,
          'note_seconds' => $proposed,
          'note' => (string) $this->t('proposed'),
          'actions' => $this->dayActions->buttons($date),
        ];
      }
      if ($date === $today) {
        $column['current'] = TRUE;
      }
      $columns[] = $column;
    }
    $columns[] = ['key' => 'total', 'label' => (string) $this->t('Total'), 'num' => TRUE];
    return $columns;
  }

  /**
   * A live total: its text, key and stored seconds.
   *
   * @param string $key
   *   The key inputs name in `sums`.
   * @param int $seconds
   *   Stored seconds.
   * @param bool $dash
   *   TRUE to show zero as a dash.
   *
   * @return array<string, int|string>
   *   Keys value, sum, seconds and, with a dash, zero.
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  private function sum(string $key, int $seconds, bool $dash): array {
    return [
      'value' => $dash && $seconds === 0 ? '—' : WorklogFormLayout::formatDuration($seconds),
      'sum' => $key,
      'seconds' => $seconds,
    ] + ($dash ? ['zero' => '—'] : []);
  }

  /**
   * The editable rows, each with the errors of its refused cells.
   *
   * @param \Drupal\bb_track\WorklogSelection $selection
   *   The active selection.
   * @param array<string, array<string, list<\Drupal\bb_track\Entity\Worklog>>> $rows
   *   Grid rows.
   * @param array<string, int>|null $schedule
   *   Scheduled seconds per day, NULL without a saved schedule.
   * @param bool $reviewing
   *   TRUE while the grid reviews a proposal.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Form state.
   *
   * @return list<array<string, mixed>>
   *   Rows of bb_theme:table.
   */
  private function entryRows(WorklogSelection $selection, array $rows, ?array $schedule, bool $reviewing, FormStateInterface $form_state): array {
    $errors = $form_state->get('cell_errors') ?? [];
    $typed = (array) ($form_state->getUserInput()['cells'] ?? []);
    // A refused or typed cell keeps its row, also when its entry is gone.
    $kept = array_filter($typed, static fn (mixed $cell): bool => is_array($cell) && ($cell['duration'] ?? '') !== '');
    foreach (array_keys($errors + $kept) as $key) {
      $rows[explode(':', (string) $key, 2)[1]] ??= [];
    }
    $dates = array_keys($this->sheet->totals($selection->weekStart, [])['recorded']);
    $table = [];
    uksort($rows, fn (string $a, string $b): int => strnatcasecmp($this->labels->name($a), $this->labels->name($b)));
    foreach ($rows as $row_key => $cells) {
      $row = ['cells' => ['label' => $this->labels->cell($row_key)]];
      foreach ($dates as $date) {
        $key = $date . ':' . $row_key;
        $entries = $cells[$date] ?? [];
        $posted = is_array($typed[$key] ?? NULL) ? $typed[$key] : [];
        $cell = $this->dayCell($selection, $key, $entries, $posted);
        if ($cell['kind'] === 'input') {
          $cell += $this->cellSums($date, $row_key, $entries, $reviewing);
          $cell['look'] = $this->look($entries, ($schedule[$date] ?? NULL) === 0);
        }
        if (isset($errors[$key])) {
          $error_id = 'week-error-' . str_replace(':', '-', $key);
          $row['errors'][] = ['id' => $error_id, 'text' => WeekDayActions::label($date) . ' · ' . $errors[$key]];
          $cell = ['look' => 'error', 'described_by' => $error_id, 'autofocus' => $key === array_key_first($errors)] + $cell;
        }
        $row['cells'][$date] = $cell;
      }
      $seconds = array_sum(array_map(self::seconds(...), $cells));
      $row['cells']['total'] = ['kind' => 'text', 'emphasis' => 'strong'] + $this->sum('row:' . $row_key, $seconds, FALSE);
      $table[] = $row;
    }
    return $table;
  }

  /**
   * What a cell's value is: proposed, recorded, empty or a day off.
   *
   * @param list<\Drupal\bb_track\Entity\Worklog> $entries
   *   Live entries of the cell.
   * @param bool $day_off
   *   TRUE when the schedule has no hours on this day.
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  private function look(array $entries, bool $day_off): string {
    if ($entries === []) {
      return $day_off ? 'day_off' : 'empty';
    }
    $proposed = array_filter($entries, static fn (Worklog $entry): bool => $entry->get('state')->value === 'proposed');
    return $proposed === [] ? 'recorded' : 'proposed';
  }

  /**
   * The Add row action below the editable rows.
   *
   * @return array{cells: array<string, array<string, mixed>>}
   *   Row of bb_theme:table.
   */
  private function addRow(WorklogSelection $selection): array {
    $link = $this->dialogLink(Url::fromRoute('bb_track.week.add_row'), $this->weekAddress($selection));
    return [
      'cells' => [
        'label' => [
          'kind' => 'action',
          'label' => (string) $this->t('Add row'),
          'icon' => 'plus',
          'href' => $link['url'],
          'hx' => $link['hx'],
        ],
      ],
    ];
  }

  /**
   * The sum rows: proposed and recorded while reviewing, total, schedule.
   *
   * @param array{recorded: array<string, int>, proposed: array<string, int>} $totals
   *   Seconds per day.
   * @param array<string, int>|null $schedule
   *   Scheduled seconds per day, NULL without a saved schedule.
   * @param bool $reviewing
   *   TRUE while the grid reviews a proposal.
   *
   * @return list<array<string, mixed>>
   *   Rows of bb_theme:table.
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  private function sumRows(array $totals, ?array $schedule, bool $reviewing): array {
    $total = ['label' => ['kind' => 'text', 'value' => (string) $this->t('Total'), 'emphasis' => 'strong']];
    foreach ($totals['recorded'] as $date => $recorded) {
      $total[$date] = $this->sum('day:' . $date, $recorded + $totals['proposed'][$date], ($schedule[$date] ?? NULL) === 0);
    }
    $total['total'] = $this->sum('total', array_sum($totals['recorded']) + array_sum($totals['proposed']), FALSE);
    $rows = $reviewing ? [
      $this->quietRow((string) $this->t('Proposed — not yet recorded'), $totals['proposed'], 'proposed'),
      $this->quietRow((string) $this->t('Recorded'), $totals['recorded'], 'recorded'),
    ] : [];
    $rows[] = ['cells' => array_map(static fn (array $cell): array => $cell + ['kind' => 'text', 'emphasis' => 'strong'], $total)];
    if ($schedule !== NULL) {
      $rows[] = $this->quietRow((string) $this->t('Schedule'), $schedule);
    }
    return $rows;
  }

  /**
   * Seconds of a cell's entries.
   *
   * @param list<\Drupal\bb_track\Entity\Worklog> $entries
   *   Live entries.
   */
  private static function seconds(array $entries): int {
    return array_sum(array_map(static fn (Worklog $entry): int => (int) $entry->get('duration_seconds')->value, $entries));
  }

  /**
   * The totals a cell's typed value moves before Save.
   *
   * Every cell moves its row, its day and the week. A proposed cell, and an
   * empty cell while a proposal is reviewed, also move the proposed totals,
   * any other the recorded ones.
   *
   * @param string $date
   *   Y-m-d.
   * @param string $row_key
   *   The "project:ticket" row key.
   * @param list<\Drupal\bb_track\Entity\Worklog> $entries
   *   Live entries of the cell.
   * @param bool $proposal
   *   TRUE while an open proposal is reviewed.
   *
   * @return array{stored: int, sums: list<string>}
   *   Stored seconds and total keys.
   */
  private function cellSums(string $date, string $row_key, array $entries, bool $proposal): array {
    $entry = $entries[0] ?? NULL;
    $state = ($entry instanceof Worklog ? $entry->get('state')->value === 'proposed' : $proposal) ? 'proposed' : 'recorded';
    return [
      'stored' => self::seconds($entries),
      'sums' => ['row:' . $row_key, 'day:' . $date, 'total', $state . ':' . $date, $state . ':total'],
    ];
  }

  /**
   * Whether the grid reviews the viewer's open proposal.
   */
  private function openProposal(WorklogSelection $selection): bool {
    $id = $selection->submission['id'] ?? NULL;
    $submission = $id === NULL ? NULL : $this->entityTypeManager->getStorage('bb_track_submission')->load($id);
    return $submission instanceof Submission && $submission->get('state')->value === 'proposed';
  }

  /**
   * One day cell: an input for zero or one entry, a dialog link for several.
   *
   * @param \Drupal\bb_track\WorklogSelection $selection
   *   The active selection.
   * @param string $key
   *   The "date:project:ticket" cell key.
   * @param list<\Drupal\bb_track\Entity\Worklog> $entries
   *   Live entries of the cell.
   * @param array<string, mixed> $posted
   *   The duration, entry and version last posted for this cell, if any.
   *
   * @return array<string, mixed>
   *   Cell of bb_theme:table.
   */
  private function dayCell(WorklogSelection $selection, string $key, array $entries, array $posted): array {
    [$date, $row_key] = explode(':', $key, 2);
    $typed = $posted['duration'] ?? NULL;
    if ($typed === '' && !isset($posted['entry'])) {
      // Empty when posted: an entry stored since then shows as it is.
      $typed = NULL;
    }
    $sum = self::seconds($entries);
    $locked = $this->lockedCell($selection, $key, $entries, $sum);
    if ($locked !== NULL) {
      return $locked;
    }
    $entry = $entries[0] ?? NULL;
    $cell = [
      'kind' => 'input',
      'name' => 'cells[' . $key . '][duration]',
      'value' => is_string($typed) ? $typed : ($entry ? WorklogFormLayout::formatDuration($sum) : ''),
      'label' => WeekDayActions::label($date) . ' · ' . $this->labels->name($row_key),
      'time' => 'duration',
    ];
    if ($entry instanceof Worklog) {
      $cell += $this->entryCellDetails($selection, $key, $entry);
    }
    if (is_string($typed)) {
      // A posted cell keeps the entry and version it was typed against, so a
      // later save cannot silently overwrite a change made elsewhere.
      $cell['hidden'] = [];
      foreach (['entry', 'version'] as $field) {
        if (is_string($posted[$field] ?? NULL)) {
          $cell['hidden']['cells[' . $key . '][' . $field . ']'] = $posted[$field];
        }
      }
    }
    return $cell;
  }

  /**
   * The cell of several, or of one billed or approved entry, else NULL.
   *
   * @param \Drupal\bb_track\WorklogSelection $selection
   *   The active selection.
   * @param string $key
   *   The "date:project:ticket" cell key.
   * @param list<\Drupal\bb_track\Entity\Worklog> $entries
   *   Live entries of the cell.
   * @param int $sum
   *   Seconds of the cell.
   *
   * @return array<string, mixed>|null
   *   Cell of bb_theme:table.
   */
  private function lockedCell(WorklogSelection $selection, string $key, array $entries, int $sum): ?array {
    if (count($entries) > 1) {
      return $this->multiEntryCell($selection, $key, $entries, $sum);
    }
    $entry = $entries[0] ?? NULL;
    $duration = WorklogFormLayout::formatDuration($sum);
    $billed = $entry?->billedLabel();
    if ($billed !== NULL) {
      return ['kind' => 'badge', 'label' => $billed, 'tone' => 'neutral', 'suffix' => $duration];
    }
    return $entry?->get('state')->value === 'approved' ? ['kind' => 'text', 'value' => $duration] : NULL;
  }

  /**
   * The cell of several entries: sum and count, opening them in the dialog.
   *
   * @param \Drupal\bb_track\WorklogSelection $selection
   *   The active selection.
   * @param string $key
   *   The "date:project:ticket" cell key.
   * @param list<\Drupal\bb_track\Entity\Worklog> $entries
   *   Live entries of the cell.
   * @param int $sum
   *   Their seconds.
   *
   * @return array<string, mixed>
   *   Cell of bb_theme:table.
   */
  private function multiEntryCell(WorklogSelection $selection, string $key, array $entries, int $sum): array {
    [$date, $project, $ticket] = explode(':', $key);
    $url = Url::fromRoute('bb_track.week.cell', ['date' => $date, 'project' => $project, 'ticket' => $ticket]);
    if ($selection->submission !== NULL) {
      // An entry added in the dialog joins the submission under review.
      $url->setOption('query', ['submission' => $selection->submission['uuid']]);
    }
    $total = WorklogFormLayout::formatDuration($sum);
    $parts = array_map(static fn (Worklog $entry): string => self::duration($entry), $entries);
    return [
      'kind' => 'entries',
      'value' => $total,
      'count' => count($entries),
      'label' => WeekDayActions::label($date) . ' · ' . $this->labels->name($project . ':' . $ticket) . ': '
        . $this->t('@total, @count entries, edit', ['@total' => $total, '@count' => count($entries)]),
      'exact' => (string) $this->t('@count entries · @parts · click to edit', [
        '@count' => count($entries),
        '@parts' => implode(' + ', $parts),
      ]),
      'look' => $this->look($entries, FALSE),
    ] + $this->dialogLink($url, $this->weekAddress($selection));
  }

  /**
   * An entry's duration as H:MM.
   */
  private static function duration(Worklog $entry): string {
    return WorklogFormLayout::formatDuration((int) $entry->get('duration_seconds')->value);
  }

  /**
   * Hidden fields and edit link added when a cell has a live entry.
   *
   * @return array<string, mixed>
   *   Additional cell keys.
   */
  private function entryCellDetails(WorklogSelection $selection, string $key, Worklog $entry): array {
    $edit = $this->dialogLink(Url::fromRoute('bb_track.worklog.edit', ['bb_track_worklog' => $entry->uuid()]), $this->weekAddress($selection));
    return [
      'hidden' => [
        'cells[' . $key . '][entry]' => (string) $entry->id(),
        'cells[' . $key . '][version]' => $entry->version(),
      ],
      'url' => $edit['url'],
      'hx' => $edit['hx'],
      'url_label' => (string) $this->t('Details'),
    ];
  }

  /**
   * A quiet sum row that shows zero as a dash.
   *
   * @param string $label
   *   The row label.
   * @param array<string, int> $days
   *   Seconds per day.
   * @param string|null $key
   *   Prefix of the live total keys, or NULL for a fixed line.
   *
   * @return array{cells: array<string, array<string, mixed>>}
   *   Row of bb_theme:table.
   */
  private function quietRow(string $label, array $days, ?string $key = NULL): array {
    $cells = ['label' => ['kind' => 'text', 'value' => $label, 'emphasis' => 'faint']];
    foreach ([...$days, 'total' => array_sum($days)] as $date => $seconds) {
      $sum = $this->sum($key . ':' . $date, $seconds, TRUE);
      $cells[$date] = ['kind' => 'text', 'emphasis' => 'faint'] + ($key === NULL ? ['value' => $sum['value']] : $sum);
    }
    return ['cells' => $cells];
  }

}
