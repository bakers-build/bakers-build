<?php

declare(strict_types=1);

namespace Drupal\bb_track\Plugin\views\style;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_track\Entity\Submission;
use Drupal\bb_track\Entity\Worklog;
use Drupal\bb_track\Form\SubmissionActionForm;
use Drupal\bb_track\Form\WorklogFormLayout;
use Drupal\bb_track\Form\WorklogWeekForm;
use Drupal\bb_track\Plugin\views\filter\WorklogPeriod;
use Drupal\bb_track\ProposalFacts;
use Drupal\bb_track\Proposals;
use Drupal\bb_track\WeekSheet;
use Drupal\bb_track\WorklogAggregates;
use Drupal\bb_track\WorklogCalendar as Calendar;
use Drupal\bb_track\WorklogSelection;
use Drupal\user\UserInterface;
use Drupal\views\Attribute\ViewsStyle;
use Drupal\views\Plugin\views\style\StylePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Renders the time calendar: week strip, day rows or week grid, total.
 *
 * Hands plain data to the presenter template; every total comes from
 * WorklogAggregates over the same selection the rows use.
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
#[ViewsStyle(
  id: 'bb_worklog_calendar',
  title: new TranslatableMarkup('Time calendar'),
  help: new TranslatableMarkup('Week strip with daily totals, day rows or a week grid.'),
  theme: 'views_view_bb_worklog_calendar',
  display_types: ['normal'],
)]
final class WorklogCalendar extends StylePluginBase {

  /**
   * {@inheritdoc}
   *
   * @var bool
   */
  protected $usesRowPlugin = FALSE;

  /**
   * {@inheritdoc}
   *
   * @var bool
   */
  protected $usesFields = FALSE;

  /**
   * {@inheritdoc}
   *
   * @var bool
   */
  protected $usesGrouping = FALSE;

  /**
   * {@inheritdoc}
   *
   * @var bool
   */
  protected $usesRowClass = FALSE;

  /**
   * Totals source.
   */
  protected WorklogAggregates $aggregates;

  /**
   * Label source.
   */
  protected Calendar $calendar;

  /**
   * Builds the week and submission forms.
   */
  protected FormBuilderInterface $formBuilder;

  /**
   * The own week's rows and totals.
   */
  protected WeekSheet $sheet;

  /**
   * The viewer's proposals.
   */
  protected Proposals $proposals;

  /**
   * Words what a proposal holds.
   */
  protected ProposalFacts $facts;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->aggregates = $container->get('bb_track.worklog_aggregates');
    $instance->calendar = $container->get('bb_track.worklog_calendar');
    $instance->formBuilder = $container->get('form_builder');
    $instance->sheet = $container->get('bb_track.week_sheet');
    $instance->proposals = $container->get('bb_track.proposals');
    $instance->facts = $container->get('bb_track.proposal_facts');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function evenEmpty(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function render(): array {
    $filter = $this->periodFilter();
    if (!$filter instanceof WorklogPeriod) {
      return [];
    }
    $selection = $filter->selection();
    // First: a posted day action changes what everything below reads.
    $week_form = $this->weekForm($selection);
    $days = $this->aggregates->secondsByDay($selection);
    $is_day = $selection->mode === 'day';
    // Week mode carries the day totals in the table head and states the week
    // total once; day mode keeps the strip as its day navigator.
    $calendar = [
      'scope' => $this->scopeSentence($filter),
      'strip' => $is_day ? $this->strip($filter, $selection, $days) : NULL,
      'mode' => $selection->mode,
      // Week mode states its total at the toolbar row's end (WorklogPeriod).
      'total' => $is_day
        ? (string) $this->t('Total recorded time: @total', ['@total' => WorklogFormLayout::formatDuration($days[$selection->date] ?? 0)])
        : NULL,
      'rows' => $selection->mode === 'day' ? $this->dayRows($filter) : [],
      'grid' => $selection->mode === 'week' && !$this->sheet->isEditable($selection) ? $this->weekGrid($filter, $selection, $days) : NULL,
      'week_form' => NULL,
      'card' => NULL,
      'proposed_total' => NULL,
      'clear_filters' => $this->clearFiltersUrl($filter, $selection),
    ];
    $proposed = $this->aggregates->proposedSeconds($selection);
    // In week mode the own timesheet carries proposals as a table row.
    if ($proposed > 0 && $is_day) {
      $calendar['proposed_total'] = (string) $this->t('Proposed — not yet recorded: @total', [
        '@total' => WorklogFormLayout::formatDuration($proposed),
      ]);
    }
    $calendar = $this->attachOwnWeek($calendar, $filter, $week_form);
    $nothing = $this->isNothing($calendar, $days, $proposed);
    $calendar['empty'] = $nothing ? (string) $this->t('No time entries for this period.') : NULL;
    // Views auto-registers style themes with view/options/rows/title only, so
    // the calendar travels in #rows.
    return [
      [
        '#theme' => $this->themeFunctions(),
        '#view' => $this->view,
        '#rows' => $calendar,
        '#cache' => [
          'contexts' => ['user', 'url.query_args', 'url.path'],
          'tags' => ['bb_track_worklog_list', 'og_membership_list', ...$this->sheetTags()],
        ],
      ],
    ];
  }

  /**
   * Cache tags of the sheets of the rows, since billing saves only the sheet.
   *
   * @return array<string>
   *   Sheet cache tags.
   */
  private function sheetTags(): array {
    $tags = [];
    foreach ($this->view->result as $row) {
      $sheet = $row->_entity instanceof Worklog ? $row->_entity->get('billing_sheet_id')->entity : NULL;
      $tags[] = $sheet?->getCacheTags() ?? [];
    }
    return array_merge(...$tags);
  }

  /**
   * The editable form of one's own week, NULL for any other calendar.
   *
   * @return array<string, mixed>|null
   *   The built form.
   */
  private function weekForm(WorklogSelection $selection): ?array {
    return $this->sheet->isEditable($selection) ? $this->formBuilder->getForm(WorklogWeekForm::class, $selection) : NULL;
  }

  /**
   * Adds the form and the state card to one's own week.
   *
   * The result of a day action stands in the card; without one it is a message.
   *
   * @param array<string, mixed> $calendar
   *   Calendar data so far.
   * @param \Drupal\bb_track\Plugin\views\filter\WorklogPeriod $filter
   *   The period filter.
   * @param array<string, mixed>|null $form
   *   The built week form, NULL for a read-only week or day.
   *
   * @return array<string, mixed>
   *   Calendar data with the week form and card added.
   */
  private function attachOwnWeek(array $calendar, WorklogPeriod $filter, ?array $form): array {
    if ($form === NULL) {
      return $calendar;
    }
    [$card, $form['actions']['#bb_hint']] = $this->stateCard($filter, $filter->selection(), $form['#day_submissions'] ?? []);
    $result = $form['#day_result'] ?? NULL;
    if ($result !== NULL && $card === NULL) {
      $this->messenger()->addStatus($result);
    }
    elseif ($result !== NULL) {
      $card['result'] = $result;
    }
    return ['card' => $card, 'week_form' => $form] + $calendar;
  }

  /**
   * Whether the calendar has nothing to show for this period.
   *
   * @param array<string, mixed> $calendar
   *   Calendar data so far.
   * @param array<string, int> $days
   *   Seconds per day.
   * @param int $proposed
   *   Proposed seconds for the week.
   */
  private function isNothing(array $calendar, array $days, int $proposed): bool {
    if ($calendar['week_form'] === NULL) {
      return $calendar['rows'] === [] && ($calendar['grid']['rows'] ?? []) === [];
    }
    return array_sum($days) + $proposed === 0;
  }

  /**
   * The card on the week's state and the hint beside Save week.
   *
   * An open proposal comes first, then a saved week that is not submitted.
   * Only one card shows: two action forms would share one form ID, and a post
   * to one could trigger the other's button.
   *
   * @param \Drupal\bb_track\Plugin\views\filter\WorklogPeriod $filter
   *   The period filter.
   * @param \Drupal\bb_track\WorklogSelection $selection
   *   The selection.
   * @param list<int> $touched
   *   Submissions a day action just changed: their card stays for other weeks.
   *
   * @return array{0: array<string, mixed>|null, 1: string}
   *   Props and actions of bb_theme:notice-card or NULL, and the hint.
   */
  private function stateCard(WorklogPeriod $filter, WorklogSelection $selection, array $touched): array {
    $rows = $this->sheet->rows($selection, (string) $this->view->getRequest()->query->get('rows', ''));
    $shown = array_merge(...array_map(static fn (array $days): array => array_merge(...array_values($days)), array_values($rows)));
    $proposed = array_values(array_filter($shown, static fn (Worklog $entry): bool => $entry->get('state')->value === 'proposed'));
    $reviewed = $selection->submission['id'] ?? NULL;
    $ids = array_unique(array_filter([...Proposals::submissionIds($proposed), ...$touched, $reviewed]));
    $entries = $this->proposals->proposed(array_values($ids));
    $drafts = $entries === [] ? array_values(array_filter($shown, self::isDraft(...))) : [];
    $submissions = [];
    foreach ($drafts as $entry) {
      $submissions[(int) $entry->get('submission_id')->target_id] = $entry->get('submission_id')->entity;
    }
    // Built without drafts too: it answers a "Submit week" of an older page.
    $actions = $this->formBuilder->getForm(SubmissionActionForm::class, array_values($submissions));
    if ($entries !== []) {
      return [
        $this->facts->card($entries, array_map(static fn (Worklog $entry): int => (int) $entry->id(), $proposed), $selection, $this->view->getRequest(), $filter->calendarUrl(...)),
        $this->facts->saveHint($entries, count($proposed), $selection->weekStart),
      ];
    }
    if ($drafts === []) {
      return [NULL, ''];
    }
    $total = array_sum(array_map(array_sum(...), $this->sheet->totals($selection->weekStart, $rows)));
    return [
      [
        'title' => (string) $this->t('This week is not submitted'),
        'badge' => (string) $this->t('Draft'),
        'text' => (string) $this->formatPlural(count($drafts), '1 entry recorded · @total h this week · submit when the week is complete', '@count entries recorded · @total h this week · submit when the week is complete', [
          '@total' => WorklogFormLayout::formatDuration($total),
        ]),
        'actions' => $actions,
      ],
      (string) $this->t('Corrections stay possible until the week is submitted.'),
    ];
  }

  /**
   * Whether an entry is recorded in a submission that is still a draft.
   */
  private static function isDraft(Worklog $entry): bool {
    $submission = $entry->get('submission_id')->entity;
    return $entry->get('state')->value === 'recorded'
      && $submission instanceof Submission && $submission->get('state')->value === 'draft';
  }

  /**
   * The calendar's period filter.
   */
  private function periodFilter(): ?WorklogPeriod {
    foreach ($this->view->filter as $filter) {
      if ($filter instanceof WorklogPeriod) {
        return $filter;
      }
    }
    return NULL;
  }

  /**
   * The sentence naming the active scope.
   */
  private function scopeSentence(WorklogPeriod $filter): string {
    $label = $filter->subject()?->label() ?? '';
    return (string) match ($filter->context()) {
      'personal' => $this->t('Your recorded hours in all workspaces'),
      'team' => $this->t('Recorded hours of @team members', ['@team' => $label]),
      'project' => $this->t('Recorded hours on @project', ['@project' => $label]),
      default => $this->t('Your recorded hours in @workspace', ['@workspace' => $label]),
    };
  }

  /**
   * Week strip props.
   *
   * @param \Drupal\bb_track\Plugin\views\filter\WorklogPeriod $filter
   *   The period filter.
   * @param \Drupal\bb_track\WorklogSelection $selection
   *   The selection.
   * @param array<string, int> $days
   *   Seconds per day.
   *
   * @return array<string, mixed>
   *   Props of bb_theme:week-strip.
   */
  private function strip(WorklogPeriod $filter, WorklogSelection $selection, array $days): array {
    $items = [];
    foreach ($days as $date => $seconds) {
      $day = new \DateTimeImmutable($date);
      $total = WorklogFormLayout::formatDuration($seconds);
      $items[] = [
        'weekday' => $day->format('D'),
        'date' => $day->format('d'),
        'total' => $total,
        'url' => $this->dayUrl($filter, $selection, $date, [])->toString(),
        'active' => $selection->mode === 'day' && $selection->date === $date,
        'aria_label' => $day->format('D Y-m-d') . ', ' . $total,
      ];
    }
    return [
      'label' => (string) $this->t('Days of week @date', ['@date' => $selection->weekStart]),
      'days' => $items,
      'total_label' => (string) $this->t('Week total'),
      'total' => WorklogFormLayout::formatDuration(array_sum($days)),
    ];
  }

  /**
   * Day list items of the current page.
   *
   * @return list<array<string, mixed>>
   *   Items of bb_theme:list.
   */
  private function dayRows(WorklogPeriod $filter): array {
    $show_person = in_array($filter->context(), ['team', 'project'], TRUE);
    $destination = $filter->calendarUrl($filter->selection()->query())->toString();
    $items = [];
    foreach ($this->view->result as $row) {
      $entry = $row->_entity;
      if (!$entry instanceof Worklog) {
        continue;
      }
      $cells = [
        'project' => $this->projectCell($entry),
        'description' => ['kind' => 'text', 'value' => (string) $entry->get('description')->value],
        'duration' => [
          'kind' => 'text',
          'value' => WorklogFormLayout::formatDuration((int) $entry->get('duration_seconds')->value),
        ],
      ];
      $ticket = $this->ticketCell($entry);
      if ($ticket !== NULL) {
        $cells['ticket'] = $ticket;
      }
      if ($entry->get('state')->value === 'proposed') {
        $cells['state'] = ['kind' => 'badge', 'label' => (string) $this->t('Proposed'), 'tone' => 'neutral'];
      }
      $billed = $entry->billedLabel();
      if ($billed !== NULL) {
        $cells['state'] = ['kind' => 'badge', 'label' => $billed, 'tone' => 'neutral'];
      }
      $owner = $entry->get('owner_user_id')->entity;
      if ($show_person && $owner instanceof UserInterface) {
        $cells['person'] = ['kind' => 'text', 'value' => (string) $owner->getDisplayName(), 'emphasis' => 'faint'];
      }
      if ($entry->access('update')) {
        $cells['open'] = [
          'kind' => 'link',
          'value' => (string) $this->t('Open'),
          'full_load' => TRUE,
          'url' => Url::fromRoute('bb_track.worklog.edit', [
            'bb_track_worklog' => $entry->uuid(),
          ], ['query' => ['destination' => $destination]])->toString(),
        ];
      }
      $items[] = ['cells' => $cells];
    }
    return $items;
  }

  /**
   * Project cell: "Customer · Project" link, or Unresolved project.
   *
   * @return array<string, mixed>
   *   Cell.
   */
  private function projectCell(Worklog $entry): array {
    $project = $entry->get('project_id')->entity;
    if (!$project instanceof BbProjectInterface || !$project->access('view')) {
      return ['kind' => 'text', 'value' => (string) $this->t('Unresolved project')];
    }
    return $this->linkCell($project, $this->calendar->projectLabel($project));
  }

  /**
   * Ticket cell, Unresolved ticket, or NULL when the entry has none.
   *
   * @return array<string, mixed>|null
   *   Cell.
   */
  private function ticketCell(Worklog $entry): ?array {
    if ($entry->get('ticket_id')->isEmpty()) {
      return NULL;
    }
    $ticket = $entry->get('ticket_id')->entity;
    if (!$ticket instanceof BbTicketInterface || !$ticket->access('view')) {
      return ['kind' => 'text', 'value' => (string) $this->t('Unresolved ticket'), 'emphasis' => 'faint'];
    }
    return $this->linkCell($ticket, $this->calendar->ticketLabel($ticket));
  }

  /**
   * A link cell to an entity's canonical page.
   *
   * @return array<string, mixed>
   *   Cell.
   */
  private function linkCell(EntityInterface $entity, string $label): array {
    return ['kind' => 'link', 'value' => $label, 'url' => $entity->toUrl()->toString()];
  }

  /**
   * Read-only week grid: rows by person or by project and ticket.
   *
   * @param \Drupal\bb_track\Plugin\views\filter\WorklogPeriod $filter
   *   The period filter.
   * @param \Drupal\bb_track\WorklogSelection $selection
   *   The selection.
   * @param array<string, int> $days
   *   Seconds per day, the totals row.
   *
   * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>}
   *   Props of bb_theme:table.
   */
  private function weekGrid(WorklogPeriod $filter, WorklogSelection $selection, array $days): array {
    $by_person = in_array($filter->context(), ['team', 'project'], TRUE);
    $columns = [
      [
        'key' => 'label',
        'label' => (string) ($by_person ? $this->t('Person') : $this->t('Project')),
        'row_header' => TRUE,
      ],
    ];
    foreach (array_keys($days) as $date) {
      $columns[] = [
        'key' => $date,
        'label' => (new \DateTimeImmutable($date))->format('D d'),
        'sublabel' => WorklogFormLayout::formatDuration($days[$date]),
        'num' => TRUE,
      ];
    }
    $columns[] = ['key' => 'total', 'label' => (string) $this->t('Total'), 'num' => TRUE];
    $rows = [];
    foreach ($this->aggregates->grid($selection, $by_person ? 'person' : 'project_ticket') as $grid_row) {
      $cells = ['label' => ['kind' => 'text', 'value' => $grid_row['label']]];
      foreach ($grid_row['days'] as $date => $seconds) {
        $cells[$date] = $this->gridCell($filter, $selection, $date, $seconds, $grid_row['filter']);
      }
      $cells['total'] = ['kind' => 'text', 'value' => WorklogFormLayout::formatDuration($grid_row['total'])];
      $rows[] = ['cells' => $cells];
    }
    return ['columns' => $columns, 'rows' => $rows, 'row_height' => 'md'];
  }

  /**
   * One grid cell: a link to that day filtered to the row, or a dash.
   *
   * @param \Drupal\bb_track\Plugin\views\filter\WorklogPeriod $filter
   *   The period filter.
   * @param \Drupal\bb_track\WorklogSelection $selection
   *   The selection.
   * @param string $date
   *   Y-m-d.
   * @param int $seconds
   *   Recorded seconds.
   * @param array<string, int> $row_filter
   *   The row's filter values.
   *
   * @return array<string, mixed>
   *   Cell.
   */
  private function gridCell(WorklogPeriod $filter, WorklogSelection $selection, string $date, int $seconds, array $row_filter): array {
    if ($seconds === 0) {
      return ['kind' => 'text', 'value' => '–', 'emphasis' => 'faint'];
    }
    $value = WorklogFormLayout::formatDuration($seconds);
    if ($row_filter === []) {
      return ['kind' => 'text', 'value' => $value];
    }
    return [
      'kind' => 'link',
      'value' => $value,
      'url' => $this->dayUrl($filter, $selection, $date, $row_filter)->toString(),
    ];
  }

  /**
   * The same period without its project, ticket, person and billing filters.
   */
  private function clearFiltersUrl(WorklogPeriod $filter, WorklogSelection $selection): ?string {
    if (!$selection->valid || ($selection->project ?? $selection->ticket ?? $selection->person ?? $selection->billing) === NULL) {
      return NULL;
    }
    $query = array_diff_key($selection->query(), array_flip(['project', 'ticket', 'person', 'billing']));
    return $filter->calendarUrl($query)->toString();
  }

  /**
   * Day address keeping the current filters, narrowed by extra values.
   *
   * @param \Drupal\bb_track\Plugin\views\filter\WorklogPeriod $filter
   *   The period filter.
   * @param \Drupal\bb_track\WorklogSelection $selection
   *   The selection.
   * @param string $date
   *   Y-m-d.
   * @param array<string, int> $narrow
   *   Extra filter values.
   */
  private function dayUrl(WorklogPeriod $filter, WorklogSelection $selection, string $date, array $narrow): Url {
    $query = $selection->valid ? $selection->query() : [];
    $query['mode'] = 'day';
    $query['date'] = $date;
    foreach ($narrow as $key => $value) {
      $query[$key] = (string) $value;
    }
    return $filter->calendarUrl($query);
  }

}
