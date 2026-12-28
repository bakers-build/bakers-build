<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Template\Attribute;
use Drupal\Core\Url;
use Drupal\bb_core\Form\OverlayTrigger;
use Drupal\bb_core\Time\BbDate;
use Drupal\bb_track\Entity\Worklog;
use Drupal\bb_track\Form\WorklogFormLayout;
use Symfony\Component\HttpFoundation\Request;

/**
 * States in words what a time proposal holds, and where.
 */
final class ProposalFacts {

  use StringTranslationTrait;

  /**
   * Constructs the service.
   */
  public function __construct(private BbDate $bbDate) {}

  /**
   * The entries' hours, as "18:30".
   *
   * @param array<int, \Drupal\bb_track\Entity\Worklog> $entries
   *   Entries.
   */
  public static function hours(array $entries): string {
    return WorklogFormLayout::formatDuration(array_sum(array_map(static fn (Worklog $entry): int => (int) $entry->get('duration_seconds')->value, $entries)));
  }

  /**
   * The first and last day of the entries, as "Mon 14 – Wed 16 Dec".
   *
   * @param non-empty-array<int, \Drupal\bb_track\Entity\Worklog> $entries
   *   Entries.
   */
  public static function days(array $entries): string {
    $dates = array_map(static fn (Worklog $entry): string => $entry->get('work_date')->value, $entries);
    return self::range(min($dates), max($dates), 'D ');
  }

  /**
   * The entries outside a week, grouped by the Monday of theirs.
   *
   * @param array<int, \Drupal\bb_track\Entity\Worklog> $entries
   *   Entries in chronological order.
   * @param string $week_start
   *   Monday of the shown week, Y-m-d.
   *
   * @return array<string, non-empty-list<\Drupal\bb_track\Entity\Worklog>>
   *   Entries by Monday.
   */
  public static function otherWeeks(array $entries, string $week_start): array {
    $weeks = [];
    foreach ($entries as $entry) {
      $weeks[(new \DateTimeImmutable($entry->get('work_date')->value))->modify('monday this week')->format('Y-m-d')][] = $entry;
    }
    unset($weeks[$week_start]);
    return $weeks;
  }

  /**
   * A week as "7 – 13 Dec".
   */
  public static function week(string $monday): string {
    return self::range($monday, (new \DateTimeImmutable($monday))->modify('+6 days')->format('Y-m-d'), '');
  }

  /**
   * The note on entries that are not in the shown grid, or an empty string.
   *
   * @param array<int, \Drupal\bb_track\Entity\Worklog> $entries
   *   The whole proposal.
   * @param list<int> $shown
   *   Ids of the entries the grid shows.
   * @param string $week_start
   *   Monday of the shown week.
   */
  public function note(array $entries, array $shown, string $week_start): string {
    $weeks = self::otherWeeks($entries, $week_start);
    $here = array_udiff($entries, array_merge(...array_values($weeks)), static fn (Worklog $a, Worklog $b): int => (int) $a->id() <=> (int) $b->id());
    $hidden = array_filter($here, static fn (Worklog $entry): bool => !in_array((int) $entry->id(), $shown, TRUE));
    $lines = [];
    if ($weeks !== []) {
      $lines[] = $here === []
        ? $this->t('None of them is in this week.')
        : $this->formatPlural(count($here), '1 of them is in this week.', '@count of them are in this week.');
    }
    foreach ($weeks as $monday => $others) {
      $lines[] = $this->formatPlural(
        count($others),
        '1 entry (@total h) is in @week and stays proposed until you save that week.',
        '@count entries (@total h) are in @week and stay proposed until you save that week.',
        ['@total' => self::hours($others), '@week' => self::week($monday)],
      );
    }
    if ($hidden !== []) {
      $lines[] = $this->formatPlural(
        count($hidden),
        '1 entry (@total h) of this week is not shown here: a filter hides it or it belongs to another workspace.',
        '@count entries (@total h) of this week are not shown here: a filter hides them or they belong to another workspace.',
        ['@total' => self::hours($hidden)],
      );
    }
    return implode(' ', array_map('strval', $lines));
  }

  /**
   * What Save week does with the proposal.
   *
   * @param array<int, \Drupal\bb_track\Entity\Worklog> $entries
   *   The whole proposal.
   * @param int $shown
   *   How many of its entries the grid shows.
   * @param string $week_start
   *   Monday of the shown week.
   */
  public function saveHint(array $entries, int $shown, string $week_start): string {
    $weeks = self::otherWeeks($entries, $week_start);
    if ($weeks === []) {
      return (string) $this->t('Save week records every change of this week, proposed entries included. Nothing is submitted yet.');
    }
    $where = count($weeks) === 1 ? self::week((string) array_key_first($weeks)) : $this->t('other weeks');
    $saving = $shown === 0
      ? $this->t('Save week records every change of this week.')
      : $this->formatPlural($shown, 'Saving records the 1 proposed entry of this week.', 'Saving records the @count proposed entries of this week.');
    return $saving . ' ' . $this->formatPlural(count(array_merge(...array_values($weeks))), 'The 1 entry of @weeks stays proposed.', 'The @count entries of @weeks stay proposed.', ['@weeks' => $where]);
  }

  /**
   * What the whole open proposal holds, in this week and in others.
   *
   * @param non-empty-list<\Drupal\bb_track\Entity\Worklog> $entries
   *   Every proposed entry.
   * @param list<int> $shown
   *   Ids of the entries the grid shows.
   * @param \Drupal\bb_track\WorklogSelection $selection
   *   The selection.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request the page answers.
   * @param callable(array<string, string>): \Drupal\Core\Url $calendar_url
   *   Builds the address of the shown calendar for a query.
   *
   * @return array<string, mixed>
   *   Props and actions of bb_theme:notice-card.
   */
  public function card(array $entries, array $shown, WorklogSelection $selection, Request $request, callable $calendar_url): array {
    // A cell typed later joins the proposal, so its first entry dates it.
    $created = min(array_map(static fn (Worklog $entry): int => (int) $entry->get('created')->value, $entries));
    $ids = Proposals::submissionIds($entries);
    sort($ids);
    $discard = Url::fromRoute('bb_track.proposal.discard', ['submissions' => implode('_', $ids)]);
    $discard->setOption('query', ['destination' => OverlayTrigger::underneath($request)]);
    $links = [];
    foreach (self::otherWeeks($entries, $selection->weekStart) as $monday => $others) {
      $links[] = [
        'label' => (string) $this->t('Open @week', ['@week' => self::week($monday)]),
        'url' => $this->weekUrl($monday, $others, $selection, $calendar_url)->toString(),
      ];
    }
    return [
      'title' => (string) $this->t('Time proposal for review'),
      'badge' => (string) $this->t('Not booked'),
      'badge_appearance' => 'dashed',
      'text' => (string) $this->formatPlural(count($entries), '1 entry · @days · @total h · prepared @day at @time from your runs and activities', '@count entries · @days · @total h · prepared @day at @time from your runs and activities', [
        '@days' => self::days($entries),
        '@total' => self::hours($entries),
        '@day' => lcfirst($this->bbDate->day($created)),
        '@time' => $this->bbDate->clock($created)['#props']['label'],
      ]),
      'note' => $this->note($entries, $shown, $selection->weekStart),
      'links' => $links,
      'legend' => [
        ['look' => 'proposed', 'label' => (string) $this->t('Proposed — save or discard each day above its column')],
        ['look' => 'recorded', 'label' => (string) $this->t('Recorded')],
      ],
      'actions' => [
        '#type' => 'component',
        '#component' => 'bb_theme:button',
        '#attached' => ['library' => ['core/drupal.htmx']],
        '#props' => [
          'variant' => 'neutral',
          'label' => (string) $this->t('Discard proposal'),
          'href' => $discard->toString(),
          'attributes' => new Attribute(OverlayTrigger::attributes($discard, $request)),
        ],
      ],
    ];
  }

  /**
   * Another week of the proposal, without the filters that could hide it.
   *
   * @param string $monday
   *   Y-m-d.
   * @param list<\Drupal\bb_track\Entity\Worklog> $entries
   *   The proposal's entries of that week.
   * @param \Drupal\bb_track\WorklogSelection $selection
   *   The selection.
   * @param callable(array<string, string>): \Drupal\Core\Url $calendar_url
   *   Builds the address of the shown calendar for a query.
   */
  private function weekUrl(string $monday, array $entries, WorklogSelection $selection, callable $calendar_url): Url {
    $query = ['mode' => 'week', 'date' => $monday];
    $projects = array_map(static fn (Worklog $entry): int => (int) $entry->get('project_id')->target_id, $entries);
    $allowed = $selection->scope['projects'];
    // Only the personal calendar shows time of another workspace.
    return $allowed !== NULL && array_diff($projects, $allowed) !== []
      ? Url::fromRoute('view.worklog.personal', ['user' => $selection->viewer], ['query' => $query])
      : $calendar_url($query);
  }

  /**
   * Two dates, the month once when both share it.
   */
  private static function range(string $first, string $last, string $weekday): string {
    $from = new \DateTimeImmutable($first);
    $to = new \DateTimeImmutable($last);
    $end = $to->format($weekday . 'j M');
    return $first === $last ? $end : $from->format($weekday . ($from->format('Y-n') === $to->format('Y-n') ? 'j' : 'j M')) . ' – ' . $end;
  }

}
