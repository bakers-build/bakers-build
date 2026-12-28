<?php

declare(strict_types=1);

namespace Drupal\bb_track\Statistics;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Form\OverlayTrigger;
use Drupal\bb_track\AccountFees;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Form\BudgetsFilterForm;
use Symfony\Component\HttpFoundation\Request;

/**
 * The workspace Insights › Budgets page: controls and the account table.
 */
final class BudgetsPage {

  use StringTranslationTrait;

  /**
   * The page region a filter tick replaces.
   */
  public const string REGION_ID = 'budgets';

  /**
   * Constructs the page builder.
   */
  public function __construct(
    private readonly Budgets $budgets,
    private readonly AccountFees $fees,
    private readonly FormBuilderInterface $formBuilder,
  ) {}

  /**
   * Builds the page for one workspace.
   *
   * @return array<string, mixed>
   *   The page render array.
   */
  public function build(BbWorkspaceInterface $workspace, Request $request): array {
    $query = $request->query->all();
    $state = ($query['state'] ?? NULL) === 'archived' ? 'archived' : 'active';
    $read = $this->budgets->read($workspace, $state, is_array($query['filter'] ?? NULL) ? $query['filter'] : []);
    $build = [
      '#type' => 'container',
      '#attributes' => ['data-bakers-tab-body' => 'insights'],
      'controls' => $this->controls($workspace, $state, $read),
      'content' => [
        '#type' => 'container',
        // No htmx history snapshot: Back after a tick refetches the page.
        '#attributes' => ['id' => self::REGION_ID, 'data-hx-history' => 'false'],
        'accounts' => $read['rows'] === [] ? $this->empty($state, $read['filters']) : [
          '#type' => 'component',
          '#component' => 'bb_theme:table',
          '#props' => BudgetsTable::build($read, $this->fees->currentMonth(), fn (Account $account): array => $this->createLink($workspace, $account, $request)),
          '#attached' => ['library' => ['core/drupal.htmx']],
        ],
      ],
    ];
    (new CacheableMetadata())
      ->setCacheMaxAge(0)
      ->addCacheContexts(['user', 'url.query_args'])
      ->addCacheableDependency($workspace)
      ->applyTo($build);
    return $build;
  }

  /**
   * Active or Archived, the filters, Clear filters and the count.
   *
   * @param \Drupal\bb_core\Entity\BbWorkspaceInterface $workspace
   *   The workspace.
   * @param string $state
   *   Either `active` or `archived`.
   * @param array<string, mixed> $read
   *   What Budgets::read() returned.
   *
   * @return array<string, mixed>
   *   The controls render array.
   */
  private function controls(BbWorkspaceInterface $workspace, string $state, array $read): array {
    $filter = $read['filters'] === [] ? [] : ['filter' => $read['filters']];
    $items = [];
    foreach (['active' => $this->t('Active'), 'archived' => $this->t('Archived')] as $value => $label) {
      $items[] = [
        'label' => (string) $label,
        'url' => $this->url($workspace, $filter + ($value === 'archived' ? ['state' => $value] : []))->toString(),
        'active' => $value === $state,
      ];
    }
    $options = $read['options'] + [
      'status' => [
        ['value' => 'over', 'label' => (string) $this->t('Over budget')],
        ['value' => 'within', 'label' => (string) $this->t('Within budget')],
        ['value' => 'none', 'label' => (string) $this->t('No budget')],
      ],
    ];
    $clear = $filter === [] ? [] : [
      'link' => [
        '#type' => 'component',
        '#component' => 'bb_theme:button',
        '#props' => [
          'label' => (string) $this->t('Clear filters'),
          'href' => $this->url($workspace, $state === 'archived' ? ['state' => $state] : [])->toString(),
          'variant' => 'ghost',
        ],
      ],
    ];
    return $this->row('lg', 'split', [
      'filters' => $this->row('none', 'row', [
        'state' => [
          '#type' => 'container',
          '#attributes' => ['id' => 'budgets-state'],
          'switch' => [
            '#type' => 'component',
            '#component' => 'bb_theme:segmented_control',
            '#props' => ['label' => (string) $this->t('State'), 'items' => $items],
          ],
        ],
        'form' => $this->formBuilder->getForm(BudgetsFilterForm::class, $this->url($workspace), $state, $read['filters'], $options),
        // Present even when empty, so the first tick has a target to fill.
        'clear' => ['#type' => 'container', '#attributes' => ['id' => 'insights-clear']] + $clear,
      ]),
      'count' => [
        '#type' => 'container',
        '#attributes' => ['id' => 'budgets-count', 'role' => 'status'],
        'text' => [
          '#type' => 'component',
          '#component' => 'bb_theme:text',
          '#props' => [
            'text' => (string) $this->t('@shown of @all accounts', [
              '@shown' => count($read['rows']),
              '@all' => $read['all'],
            ]),
            'as' => 'span',
            'tone' => 'light',
          ],
        ],
      ],
    ]);
  }

  /**
   * A zone laying out its cells in a row.
   *
   * @param string $inset
   *   The zone's inset.
   * @param string $direction
   *   The zone's direction.
   * @param array<string, mixed> $content
   *   The cells.
   *
   * @return array<string, mixed>
   *   The component render array.
   */
  private function row(string $inset, string $direction, array $content): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:zone',
      '#props' => ['inset' => $inset, 'direction' => $direction, 'gap' => 'sm'],
      '#slots' => ['content' => $content],
    ];
  }

  /**
   * The explained empty state that replaces the table.
   *
   * @param string $state
   *   Either `active` or `archived`.
   * @param array<string, list<string>> $filters
   *   The accepted filters.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function empty(string $state, array $filters): array {
    $archived = $state === 'archived';
    $message = match (TRUE) {
      $filters === [] => $archived ? $this->t('No archived billing accounts.') : $this->t('No active billing accounts.'),
      $archived => $this->t('No archived billing account matches these filters. Clear them to see all.'),
      default => $this->t('No active billing account matches these filters. Clear them to see all.'),
    };
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:empty-state',
      '#props' => ['message' => (string) $message],
    ];
  }

  /**
   * Where "Create sheet" leads, and the dialog it opens with JavaScript.
   *
   * @return array{url: string, hx: array<string, string>}
   *   Values of a `link` cell.
   */
  private function createLink(BbWorkspaceInterface $workspace, Account $account, Request $request): array {
    $url = Url::fromRoute('bb_track.billing_sheet.create', [
      'bb_workspace' => $workspace->get('slug')->value,
      'bb_track_account' => $account->uuid(),
    ]);
    $hx = [];
    foreach (OverlayTrigger::attributes($url, $request) as $name => $value) {
      $hx[str_replace('data-hx-', '', $name)] = (string) $value;
    }
    return [
      'url' => $url->toString(),
      'hx' => array_intersect_key($hx, array_flip(['get', 'target', 'select', 'swap'])),
    ];
  }

  /**
   * This page with a query.
   *
   * @param \Drupal\bb_core\Entity\BbWorkspaceInterface $workspace
   *   The workspace.
   * @param array<string, mixed> $query
   *   The query.
   */
  private function url(BbWorkspaceInterface $workspace, array $query = []): Url {
    return Url::fromRoute('bb_track.workspace.insights_budgets', ['bb_workspace' => $workspace->get('slug')->value], ['query' => $query]);
  }

}
