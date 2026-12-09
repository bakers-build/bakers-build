<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\views\filter;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Plugin\views\sort\BbOrder;
use Drupal\bb_core\Ticket\TicketDocuments;
use Drupal\views\Attribute\ViewsFilter;
use Drupal\views\Plugin\views\HandlerBase;
use Drupal\views\Plugin\views\filter\FilterPluginBase;
use Drupal\views\Plugin\views\query\Sql;

/**
 * Narrows the rows to one position of a link row that counts each position.
 *
 * An exposed filter that renders a `bb_theme:segmented_control` of links in
 * place of a widget, beside an optional newest/oldest `bb_theme:action_menu`
 * for `bb_order`, like `bb_closed_rows`. The positions are configured, each a
 * set of field values, or, when none are, one per value the rows have. A
 * configured position without values takes every value the others do not
 * name. "All" is the absence of the parameter and comes first.
 *
 * Each count is the rows the same display returns with every other filter
 * and the reader's access, so a count equals the rows its position lists.
 */
#[ViewsFilter('bb_segment')]
final class BbSegment extends FilterPluginBase {

  /**
   * {@inheritdoc}
   *
   * @var bool
   */
  // phpcs:ignore Drupal.NamingConventions.ValidVariableName.LowerCamelName
  public $no_operator = TRUE;

  /**
   * Set while the counting copy of a view runs: it neither narrows nor counts.
   */
  protected static bool $counting = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function defineOptions(): array {
    $options = parent::defineOptions();
    $options['positions'] = ['default' => []];
    $options['order_menu'] = ['default' => FALSE];
    $options['label'] = ['default' => ''];
    return $options;
  }

  /**
   * {@inheritdoc}
   */
  public function canExpose(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function adminSummary(): string {
    return (string) $this->t('follows the segment links in the address');
  }

  /**
   * {@inheritdoc}
   */
  public function acceptExposedInput($input): bool {
    // The control is links without #input; query() reads the address itself.
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function buildExposedForm(&$form, FormStateInterface $form_state): void {
    $identifier = $this->identifier();
    $form[$identifier] = [
      '#type' => 'component',
      '#component' => 'bb_theme:zone',
      '#props' => ['inset' => 'none', 'gap' => 'sm', 'columns' => 1, 'direction' => 'row'],
      '#slots' => [
        'content' => [
          'segments' => [
            '#type' => 'component',
            '#component' => 'bb_theme:segmented_control',
            '#props' => [
              'label' => (string) $this->options['label'],
              'items' => $this->items(NULL),
            ],
          ],
        ],
      ],
      '#cache' => ['contexts' => ['url.path', 'url.query_args']],
    ];
    if ($this->options['order_menu']) {
      // One toolbar row: the segments left, the labelled sort right.
      $form[$identifier]['#props']['direction'] = 'split';
      $form[$identifier]['#slots']['content']['order'] = $this->orderMenu();
    }
    $exposed = array_filter(
      $this->displayHandler->getHandlers('filter') + $this->displayHandler->getHandlers('sort'),
      static fn ($handler): bool => $handler instanceof HandlerBase && $handler->isExposed(),
    );
    if (count($exposed) === 1) {
      // Links alone submit nothing, so the form's Apply button has no use.
      $form['#after_build'][] = [self::class, 'hideActions'];
    }
  }

  /**
   * Hides the exposed form's submit button.
   *
   * @param array<string, mixed> $form
   *   The built exposed form.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public static function hideActions(array $form): array {
    $form['actions']['#access'] = FALSE;
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function query(): void {
    if (self::$counting) {
      return;
    }
    $positions = $this->positions([]);
    $values = $positions[$this->active()]['values'] ?? NULL;
    if ($values === NULL || !$this->query instanceof Sql) {
      return;
    }
    $this->ensureMyTable();
    if ($values === []) {
      $named = self::named($positions);
      if ($named === []) {
        return;
      }
      $this->query->addWhere($this->options['group'], "$this->tableAlias.$this->realField", $named, 'NOT IN');
      return;
    }
    $this->query->addWhere($this->options['group'], "$this->tableAlias.$this->realField", $values, 'IN');
  }

  /**
   * {@inheritdoc}
   *
   * Counts with a copy of this display that skips the narrowing, then puts
   * the counts into the control already built.
   *
   * @param array<int, \Drupal\views\ResultRow> $values
   *   The result rows.
   */
  public function postExecute(&$values): void {
    $identifier = $this->identifier();
    if (self::$counting || !isset($this->view->exposed_widgets[$identifier])) {
      return;
    }
    self::$counting = TRUE;
    try {
      $copy = $this->view->createDuplicate();
      $copy->setRequest($this->view->getRequest());
      $copy->setDisplay($this->view->current_display);
      $copy->setArguments($this->view->args);
      $copy->setItemsPerPage(0);
      $copy->execute();
      $tally = [];
      foreach ($copy->result as $row) {
        $value = (string) ($row->_entity?->get($this->realField)->value ?? '');
        $tally[$value] = ($tally[$value] ?? 0) + 1;
      }
    }
    finally {
      self::$counting = FALSE;
    }
    $this->view->exposed_widgets[$identifier]['#slots']['content']['segments']['#props']['items'] = $this->items($tally);
  }

  /**
   * The position the address names: a configured key, a value, or `all`.
   */
  private function active(): string {
    $raw = $this->view->getRequest()->query->get($this->identifier());
    if (!is_string($raw) || $raw === '') {
      return 'all';
    }
    return $this->options['positions'] === [] || isset($this->positions([])[$raw]) ? $raw : 'all';
  }

  /**
   * The positions after "All", keyed by their parameter value.
   *
   * @param array<string, int> $tally
   *   Rows per field value; names the positions when none are configured.
   *
   * @return array<string, array{label: string, values: list<string>}>
   *   The positions.
   */
  private function positions(array $tally): array {
    $positions = [];
    foreach ($this->options['positions'] as $position) {
      $positions[(string) $position['key']] = [
        'label' => (string) $position['label'],
        'values' => array_values(array_map('strval', $position['values'])),
      ];
    }
    if ($positions !== []) {
      return $positions;
    }
    $active = $this->view->getRequest()->query->get($this->identifier());
    if (is_string($active) && $active !== '') {
      // A picked value stays a position even when no row has it any more.
      $tally += [$active => 0];
    }
    $labels = TicketDocuments::labels();
    foreach (array_keys($tally) as $value) {
      $value = (string) $value;
      $positions[$value] = [
        'label' => (string) ($labels[$value] ?? ucfirst(str_replace('_', ' ', $value))),
        'values' => [$value],
      ];
    }
    uasort($positions, static fn (array $a, array $b): int => strcmp($a['label'], $b['label']));
    return $positions;
  }

  /**
   * The values the positions name, "All" aside.
   *
   * @param array<string, array{label: string, values: list<string>}> $positions
   *   The positions.
   *
   * @return list<string>
   *   The values.
   */
  private static function named(array $positions): array {
    unset($positions['all']);
    return array_values(array_unique(array_merge(...array_values(array_column($positions, 'values')))));
  }

  /**
   * The control's links, "All" first, with counts once they are known.
   *
   * @param array<string, int>|null $tally
   *   Rows per field value, or NULL before the view ran.
   *
   * @return list<array{label: string, url: string, active: bool, count?: int}>
   *   The segmented control items.
   */
  private function items(?array $tally): array {
    $active = $this->active();
    $positions = ['all' => ['label' => (string) $this->t('All'), 'values' => array_keys($tally ?? [])]]
      + $this->positions($tally ?? []);
    $named = self::named($positions);
    $items = [];
    foreach ($positions as $key => $position) {
      $item = [
        'label' => $position['label'],
        'url' => $this->url([$this->identifier() => $key === 'all' ? NULL : $key]),
        'active' => (string) $key === $active,
      ];
      if ($tally !== NULL) {
        $counted = $position['values'] === [] ? array_diff_key($tally, array_flip($named)) : array_intersect_key($tally, array_flip($position['values']));
        $item['count'] = (int) array_sum($counted);
      }
      $items[] = $item;
    }
    return $items;
  }

  /**
   * The newest/oldest menu, its label the order now applied.
   *
   * @return array<string, mixed>
   *   A `bb_theme:action_menu` render array.
   */
  private function orderMenu(): array {
    $newest = (string) new TranslatableMarkup('Newest first');
    $oldest = (string) new TranslatableMarkup('Oldest first');
    $label = BbOrder::oldestFirst($this->view->getRequest()->query->get(BbOrder::PARAMETER)) ? $oldest : $newest;
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:action_menu',
      '#props' => [
        'label' => $label,
        'trigger_label' => $label,
        'items' => [
          ['label' => $newest, 'url' => $this->url([BbOrder::PARAMETER => NULL])],
          ['label' => $oldest, 'url' => $this->url([BbOrder::PARAMETER => 'oldest'])],
        ],
      ],
    ];
  }

  /**
   * This page with the segment and order parameters, changed as given.
   *
   * @param array<string, string|null> $change
   *   Parameters to set; NULL removes one.
   */
  private function url(array $change): string {
    // Only the two link parameters carry over; a new position restarts paging.
    $query = array_intersect_key(
      $this->view->getRequest()->query->all(),
      [$this->identifier() => TRUE, BbOrder::PARAMETER => TRUE],
    );
    $query = array_filter(array_merge($query, $change), static fn ($value): bool => $value !== NULL);
    $path = $this->view->getRequest()->getPathInfo();
    return $query === [] ? $path : $path . '?' . http_build_query($query);
  }

  /**
   * The query parameter of this filter.
   */
  private function identifier(): string {
    return (string) ($this->options['expose']['identifier'] ?: 'filter');
  }

}
