<?php

declare(strict_types=1);

namespace Drupal\bb_track\Statistics;

use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_track\BillingSheets;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Form\BillingSheetFilterForm;
use Symfony\Component\HttpFoundation\Request;

/**
 * The billing sheet list of a workspace or project: filters, figures, table.
 */
final class BillingSheetListPage {

  use StringTranslationTrait;

  /**
   * The page region a filter pick replaces.
   */
  public const REGION_ID = 'billing-sheets';

  private const PAGE_SIZE = 50;

  private const STATES = ['draft', 'billed', 'voided'];

  public function __construct(
    private readonly BillingSheets $sheets,
    private readonly FormBuilderInterface $formBuilder,
  ) {}

  /**
   * Builds the page.
   *
   * @param \Drupal\bb_core\Entity\BbWorkspaceInterface $workspace
   *   The workspace.
   * @param int|null $project
   *   The project whose sheets to list, or NULL for the whole workspace.
   * @param \Drupal\Core\Url $url
   *   The page's own address, without a query.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return array<string, mixed>
   *   The page render array.
   */
  public function build(BbWorkspaceInterface $workspace, ?int $project, Url $url, Request $request): array {
    $workspace_id = (int) $workspace->id();
    $accounts = $this->sheets->accounts($workspace_id, $project);
    $years = $this->sheets->years($workspace_id, $project);
    $chosen = $this->chosen($request->query->all(), $accounts, $years);
    ['state' => $state, 'account' => $account, 'year' => $year] = $chosen;
    $filters = array_filter([
      'workspace' => $workspace_id,
      'project' => $project,
      'account' => $account === NULL ? NULL : (int) $account->id(),
      'state' => $state,
      'year' => $year,
    ], static fn(mixed $value): bool => $value !== NULL);
    $page = (int) filter_var($request->query->all()['page'] ?? 0, FILTER_VALIDATE_INT);
    $page = min(max(0, $page), intdiv(PHP_INT_MAX, self::PAGE_SIZE));
    $result = $this->sheets->page($filters, self::PAGE_SIZE, $page * self::PAGE_SIZE);
    $last = max(0, intdiv($result['total'] - 1, self::PAGE_SIZE));
    if ($page > $last) {
      $page = $last;
      $result = $this->sheets->page($filters, self::PAGE_SIZE, $page * self::PAGE_SIZE);
    }
    $query = ['filter' => array_filter([
      'account' => $account === NULL ? [] : [(string) $account->uuid()],
      'year' => $year === $this->sheets->currentYear() ? [] : [(string) $year],
    ])];
    $figures = $this->sheets->figures($workspace_id, $year, $project, $filters['account'] ?? NULL);
    return $this->zone([
      'controls' => $this->controls($url, $chosen, $query, $accounts, $years),
      'content' => [
        '#type' => 'container',
        // No htmx history snapshot: Back after a pick refetches the page.
        '#attributes' => ['id' => self::REGION_ID, 'data-hx-history' => 'false'],
        'zone' => $this->zone([
          'figures' => $this->zone(
            $this->figures($figures, $year, $workspace),
            ['direction' => 'row', 'gap' => 'section'],
          ),
          'sheets' => $result['sheets'] === [] ? $this->empty($chosen) : $this->zone([
            'table' => $this->table($result['sheets'], $workspace),
            'pager' => $this->pager($url, $query + array_filter(['state' => $state]), $page, count($result['sheets']), $result['total']),
          ], ['gap' => 'sm']),
          'note' => $this->zone([], [
            'description' => (string) $this->t('A sheet is created from an account in Budgets ("Create sheet"). Reference is the invoice number in the billing system; a voided sheet frees its worklogs again.'),
          ]),
        ], ['gap' => 'lg']),
      ],
    ], ['gap' => 'lg']) + ['#cache' => ['max-age' => 0]];
  }

  /**
   * The filters of the request; what is not on offer is ignored.
   *
   * @param array<string, mixed> $query
   *   The request query.
   * @param array<int, \Drupal\bb_track\Entity\Account> $accounts
   *   The accounts on offer.
   * @param list<int> $years
   *   The years on offer.
   *
   * @return array{state: ?string, account: ?\Drupal\bb_track\Entity\Account, year: int}
   *   The state and account, NULL for all, and the year.
   */
  private function chosen(array $query, array $accounts, array $years): array {
    $filter = is_array($query['filter'] ?? NULL) ? $query['filter'] : [];
    $first = static fn(string $key): mixed => is_array($filter[$key] ?? NULL) ? reset($filter[$key]) : NULL;
    $account = array_values(array_filter($accounts, static fn(Account $account): bool => $account->uuid() === $first('account')))[0] ?? NULL;
    $year = array_values(array_filter($years, static fn(int $year): bool => (string) $year === $first('year')))[0] ?? $this->sheets->currentYear();
    $state = $query['state'] ?? NULL;
    return [
      'state' => in_array($state, self::STATES, TRUE) ? $state : NULL,
      'account' => $account,
      'year' => $year,
    ];
  }

  /**
   * The state switch and the Account and Year filters.
   *
   * @param \Drupal\Core\Url $url
   *   The page.
   * @param array{state: ?string, account: ?\Drupal\bb_track\Entity\Account, year: int} $chosen
   *   The filters.
   * @param array<string, mixed> $query
   *   The account and year as a query.
   * @param array<int, \Drupal\bb_track\Entity\Account> $accounts
   *   The accounts on offer.
   * @param list<int> $years
   *   The years on offer.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function controls(Url $url, array $chosen, array $query, array $accounts, array $years): array {
    $items = [];
    foreach ([NULL, ...self::STATES] as $state) {
      $items[] = [
        'label' => $state === NULL ? (string) $this->t('All') : BillingSheetFormat::state($state)['label'],
        'url' => $this->url($url, $query + array_filter(['state' => $state])),
        'active' => $state === $chosen['state'],
      ];
    }
    $entries = [
      'account' => [['value' => '', 'label' => (string) $this->t('All accounts')]],
      'year' => array_map(static fn(int $year): array => ['value' => (string) $year, 'label' => (string) $year], $years),
    ];
    foreach ($accounts as $account) {
      $entries['account'][] = ['value' => (string) $account->uuid(), 'label' => (string) $account->label()];
    }
    $selected = ['account' => (string) $chosen['account']?->uuid(), 'year' => (string) $chosen['year']];
    return $this->zone([
      'state' => [
        '#type' => 'container',
        '#attributes' => ['id' => 'billing-sheet-state'],
        'switch' => [
          '#type' => 'component',
          '#component' => 'bb_theme:segmented_control',
          '#props' => ['label' => (string) $this->t('State'), 'items' => $items],
        ],
      ],
      'filters' => $this->formBuilder->getForm(BillingSheetFilterForm::class, $url, $entries, $selected, $chosen['state'], $query['filter']),
    ], ['direction' => 'row', 'gap' => 'sm', 'align' => 'middle']);
  }

  /**
   * Draft, Billed in the year and Ready to bill.
   *
   * @param array<string, array<string, mixed>> $figures
   *   The figures of BillingSheets::figures().
   * @param int $year
   *   The year of the billed sheets.
   * @param \Drupal\bb_core\Entity\BbWorkspaceInterface $workspace
   *   The workspace, whose Budgets tab says what is ready to bill.
   *
   * @return list<array<string, mixed>>
   *   The figures.
   */
  private function figures(array $figures, int $year, BbWorkspaceInterface $workspace): array {
    $labels = [
      'draft' => $this->t('Draft'),
      'billed' => $this->t('Billed in @year', ['@year' => $year]),
      'ready' => $this->t('Ready to bill'),
    ];
    $tiles = [];
    foreach ($labels as $key => $label) {
      $figure = $figures[$key];
      $detail = [];
      if (isset($figure['count'])) {
        $detail[] = (string) $this->formatPlural($figure['count'], '1 sheet', '@count sheets');
      }
      if ($figure['unknown'] !== []) {
        // Plain text: the component escapes it.
        $detail[] = PlainTextOutput::renderFromHtml($this->formatPlural(count($figure['unknown']), 'without @names, which has no rate', 'without @names, which have no rate', ['@names' => implode(', ', $figure['unknown'])]));
      }
      elseif (($figure['count'] ?? 0) > 0 && count($figure['accounts']) === 1) {
        $detail[] = $figure['accounts'][0];
      }
      if ($key === 'ready') {
        $detail[] = (string) $this->t('see Budgets');
      }
      $tiles[] = BillingSheetFormat::figure((string) $label, BillingSheetFormat::money($figure['amount']), implode(' · ', $detail), $key === 'ready' ? 'bb_track_worklog' : 'bb_track_billing_sheet');
    }
    $tiles[2]['#props']['url'] = Url::fromRoute('bb_track.workspace.insights_budgets', ['bb_workspace' => $workspace->get('slug')->value])->toString();
    return $tiles;
  }

  /**
   * The table of sheets.
   *
   * @param list<array<string, mixed>> $sheets
   *   The sheets as BillingSheets::read() gives them.
   * @param \Drupal\bb_core\Entity\BbWorkspaceInterface $workspace
   *   Their workspace.
   *
   * @return array<string, mixed>
   *   The component render array.
   */
  private function table(array $sheets, BbWorkspaceInterface $workspace): array {
    $rows = [];
    foreach ($sheets as $read) {
      $rows[] = [
        'cells' => [
          'number' => [
            'kind' => 'link',
            'mono' => TRUE,
            'value' => $read['number'],
            'url' => Url::fromRoute('entity.bb_track_billing_sheet.canonical', [
              'bb_workspace' => $workspace->get('slug')->value,
              'bb_track_billing_sheet' => $read['uuid'],
            ])->toString(),
          ],
          'state' => ['kind' => 'badge'] + BillingSheetFormat::state($read['state']),
          'account' => [
            'kind' => 'stack',
            'lines' => [
              [
                ['kind' => 'text', 'value' => (string) $read['account']['name']],
                ['kind' => 'badge', 'label' => BillingSheetFormat::type($read), 'outlined' => TRUE],
              ],
            ],
          ],
          'period' => ['kind' => 'text', 'value' => BillingSheetFormat::covers($read)],
          'hours' => ['kind' => 'text', 'value' => BillingSheetFormat::hours($read['totals']['seconds'])],
          'amount' => ['kind' => 'text', 'value' => BillingSheetFormat::money($read['totals']['amount'])],
          'reference' => ['kind' => 'text', 'value' => (string) ($read['external_reference'] ?? '—')],
        ],
      ] + ($read['state'] === 'voided' ? ['emphasis' => 'muted'] : []);
    }
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:table',
      '#props' => [
        'variant' => 'run_detail',
        'columns' => [
          ['key' => 'number', 'label' => (string) $this->t('Number')],
          ['key' => 'state', 'label' => (string) $this->t('State')],
          ['key' => 'account', 'label' => (string) $this->t('Account')],
          ['key' => 'period', 'label' => (string) $this->t('Period')],
          ['key' => 'hours', 'label' => (string) $this->t('Hours'), 'num' => TRUE],
          ['key' => 'amount', 'label' => (string) $this->t('Amount'), 'num' => TRUE],
          ['key' => 'reference', 'label' => (string) $this->t('Reference')],
        ],
        'rows' => $rows,
      ],
    ];
  }

  /**
   * What the filters looked for and did not find.
   *
   * @param array{state: ?string, account: ?\Drupal\bb_track\Entity\Account, year: int} $chosen
   *   The filters.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function empty(array $chosen): array {
    $args = ['@year' => $chosen['year'], '@account' => (string) $chosen['account']?->label()];
    $where = $chosen['account'] === NULL ? $this->t('in @year', $args) : $this->t('for @account in @year', $args);
    $what = match ($chosen['state']) {
      'draft' => $this->t('There is no draft billing sheet @where.', ['@where' => $where]),
      'billed' => $this->t('There is no billed billing sheet @where.', ['@where' => $where]),
      'voided' => $this->t('There is no voided billing sheet @where.', ['@where' => $where]),
      default => $this->t('There is no billing sheet @where.', ['@where' => $where]),
    };
    return $this->zone([
      '#type' => 'component',
      '#component' => 'bb_theme:empty-state',
      '#props' => [
        'title' => (string) $this->t('No billing sheets'),
        // Plain text: the component escapes it.
        'message' => PlainTextOutput::renderFromHtml($what . ' ' . $this->t('The year is the one in the sheet number.')),
      ],
    ], []);
  }

  /**
   * Position, Previous and Next, when there is more than one page.
   *
   * @param \Drupal\Core\Url $url
   *   The page.
   * @param array<string, mixed> $query
   *   The filters as a query.
   * @param int $page
   *   The page on show.
   * @param int $shown
   *   The rows on it.
   * @param int $total
   *   All rows.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function pager(Url $url, array $query, int $page, int $shown, int $total): array {
    if ($total <= self::PAGE_SIZE) {
      return [];
    }
    $from = $page * self::PAGE_SIZE;
    $content = [
      'position' => [
        '#type' => 'component',
        '#component' => 'bb_theme:collection-position',
        '#props' => ['from' => $from + 1, 'to' => $from + $shown, 'total' => $total, 'noun' => 'billing sheets'],
      ],
    ];
    foreach (['Previous' => $page - 1, 'Next' => $page + 1] as $label => $target) {
      if ($target >= 0 && $target * self::PAGE_SIZE < $total) {
        $content[$label] = [
          '#type' => 'component',
          '#component' => 'bb_theme:button',
          '#props' => [
            'label' => (string) ($label === 'Next' ? $this->t('Next') : $this->t('Previous')),
            'href' => $this->url($url, $query + array_filter(['page' => $target])),
          ],
        ];
      }
    }
    return $this->zone($content, ['direction' => 'row', 'gap' => 'sm']);
  }

  /**
   * The page's address with a query.
   *
   * @param \Drupal\Core\Url $url
   *   The page.
   * @param array<string, mixed> $query
   *   The query.
   */
  private function url(Url $url, array $query): string {
    return (clone $url)->setOption('query', array_filter($query))->toString();
  }

  /**
   * A zone around some content.
   *
   * @param array<mixed> $content
   *   The content.
   * @param array<string, mixed> $props
   *   The zone's props.
   *
   * @return array<string, mixed>
   *   The component render array.
   */
  private function zone(array $content, array $props): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:zone',
      '#props' => $props + ['inset' => 'none'],
      '#slots' => ['content' => $content],
    ];
  }

}
