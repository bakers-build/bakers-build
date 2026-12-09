<?php

declare(strict_types=1);

namespace Drupal\bb_core\Hook;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\bb_core\Plugin\UiPatterns\Source\ViewSearchToolbarSource;
use Drupal\bb_core\Plugin\views\filter\BbClosedRows;
use Drupal\views\ViewExecutable;

/**
 * Moves a listing's search and sort fields into its toolbar.
 *
 * A view whose Display Builder tree places the "[View] Search and sort" source
 * prints its search field (identifier `title`) and BEF's combined sort select
 * there, above the list, instead of inside the exposed form. The fields stay
 * part of that form through the HTML `form` attribute, so search, sort and the
 * remaining filters always submit together. Only where they print changes:
 * the form was already built and processed when this runs.
 */
final class ListingToolbarHooks {

  use StringTranslationTrait;

  /**
   * The exposed elements the toolbar takes, in toolbar order.
   */
  private const ELEMENTS = ['title', 'sort_bef_combine'];

  /**
   * The leading icon of a toolbar element, by key.
   */
  private const ICONS = ['title' => 'search'];

  /**
   * Pager extras of a listing, keyed by pager element: range and page size.
   *
   * The Display Builder pager source renders the pager inside the view's own
   * render, after preprocess_views_view, so the extras wait here for it.
   *
   * @var array<int, array<string, mixed>>
   */
  private array $pagerExtras = [];

  /**
   * Implements hook_preprocess_views_view().
   *
   * First, so Display Builder's own preprocess already sees the moved
   * elements when it builds its sources.
   *
   * @param array<string, mixed> $variables
   *   The views-view variables.
   */
  #[Hook('preprocess_views_view', order: Order::First)]
  public function preprocessViewsView(array &$variables): void {
    $view = $variables['view'] ?? NULL;
    if (!$view instanceof ViewExecutable || empty($variables['exposed']) || !$this->placesToolbar($view)) {
      return;
    }
    $exposed = &$variables['exposed'];
    $form_id = $exposed['#id'] ?? NULL;
    if (!is_string($form_id)) {
      return;
    }

    $toolbar = [];
    foreach (self::ELEMENTS as $key) {
      if (!isset($exposed[$key])) {
        continue;
      }
      $element = $exposed[$key];
      $element['#attributes']['form'] = $form_id;
      // Toolbar order is search, then sort, whatever weight the form gave.
      $element['#weight'] = count($toolbar);
      // The bar's 44 px controls; the search leads with its icon.
      $element['#bb_size'] = 'lg';
      $element['#bb_icon'] = self::ICONS[$key] ?? '';
      // Views sets exposed labels in the exposed form's own preprocess, which
      // a moved element no longer passes through.
      foreach ($exposed['#info'] ?? [] as $info) {
        if (($info['value'] ?? NULL) === $key && !empty($info['label'])) {
          $element['#title'] = $info['label'];
        }
      }
      $toolbar[$key] = $element;
      // UI Patterns' "view_exposed" source renders $view->exposed_widgets, not
      // the preprocessed variable.
      unset($exposed[$key], $view->exposed_widgets[$key]);
    }
    $variables['bb_toolbar'] = $toolbar;
    $this->holdPagerExtras($view, $exposed);
    $this->groupMoreFilters($view, $exposed);
    $variables['bb_active_count'] = $this->activeCount($view);
    $variables['bb_total_label'] = $this->totalLabel($view);
  }

  /**
   * Turns the exposed form into one filter row (BAKERS-466).
   *
   * The pills (`bb_option_picker` widgets set to `field`) and the closed-rows
   * switch stay in the row; every other filter moves into one "More filters"
   * pill, whose panel lists them in their labelled facet form. The elements
   * stay inside the exposed form, so they still submit with it. A view with no
   * pill keeps its own exposed-form layout untouched.
   *
   * @param \Drupal\views\ViewExecutable $view
   *   The view being rendered.
   * @param array<string, mixed> $exposed
   *   The exposed form render array.
   */
  private function groupMoreFilters(ViewExecutable $view, array &$exposed): void {
    $has_pill = array_filter($exposed['#info'] ?? [], fn ($info) => ($exposed[$info['value'] ?? '']['#props']['variant'] ?? '') === 'field');
    if ($has_pill === []) {
      return;
    }
    $more = $plain = $chosen = [];
    $labels = [];
    foreach ($exposed['#info'] ?? [] as $info) {
      $key = $info['value'] ?? NULL;
      if (!$this->movesToMore($exposed, $key)) {
        continue;
      }
      $element = $exposed[$key];
      $chosen = [...$chosen, ...$this->chosenLabels($element)];
      // A drill-in row of the "More filters" panel; a plain control (the
      // sub-tickets checkbox) lines up with the rows, after them.
      $is_picker = ($element['#type'] ?? '') === 'component';
      if ($is_picker) {
        $element['#props']['variant'] = 'row';
        $more[$key] = $element;
      }
      if (!$is_picker) {
        $element['#wrapper_attributes']['class'][] = 'flex h-8 items-center px-2';
        // The slot sorts by weight: after every row.
        $element['#weight'] = 100;
        $plain[$key] = $element;
      }
      $labels[] = mb_strtolower((string) ($info['label'] ?? $key));
      unset($exposed[$key], $view->exposed_widgets[$key]);
    }
    $exposed['#bb_row'] = $view->exposed_widgets['#bb_row'] = TRUE;
    // The form must not be the row's one flex item: its controls are.
    $exposed['#attributes']['class'][] = 'contents';
    $view->exposed_widgets['#attributes']['class'][] = 'contents';
    $more += $plain;
    if ($more === []) {
      return;
    }
    $exposed['bb_more'] = $view->exposed_widgets['bb_more'] = [
      '#type' => 'component',
      '#component' => 'bb_theme:option_picker',
      '#props' => [
        'variant' => 'field',
        'label' => (string) $this->t('More filters'),
        'chevron' => TRUE,
        // What the panel narrows by shows on the closed pill.
        'value_labels' => $chosen,
        'id' => 'filter-more',
        'open' => FALSE,
        'aria_label' => (string) $this->t('More filters: @list.', ['@list' => implode(', ', $labels)]),
      ],
      '#slots' => ['options' => $more],
      // After the pills, before the form's actions.
      '#weight' => 90,
    ];
  }

  /**
   * Whether an exposed filter belongs in the "More filters" panel.
   *
   * @param array<string, mixed> $exposed
   *   The exposed form render array.
   * @param mixed $key
   *   The filter's identifier, as the form's `#info` names it.
   */
  private function movesToMore(array $exposed, mixed $key): bool {
    if (!is_string($key) || !isset($exposed[$key]) || in_array($key, [...self::ELEMENTS, 'closed'], TRUE)) {
      return FALSE;
    }
    $element = $exposed[$key];
    return ($element['#type'] ?? '') !== 'hidden'
      && ($element['#access'] ?? TRUE) !== FALSE
      && ($element['#props']['variant'] ?? '') !== 'field';
  }

  /**
   * The values one "More filters" control has chosen, as its pill states them.
   *
   * @param array<string, mixed> $element
   *   A picker component or a plain form control (the sub-tickets checkbox).
   *
   * @return list<string>
   *   The chosen values' labels; a checked checkbox reads as its title.
   */
  private function chosenLabels(array $element): array {
    if (($element['#type'] ?? '') === 'component') {
      return array_values(array_map('strval', $element['#props']['value_labels'] ?? []));
    }
    return empty($element['#value']) ? [] : [(string) ($element['#title'] ?? '')];
  }

  /**
   * The listing's total as the filter row states it, e.g. "248 tickets".
   */
  private function totalLabel(ViewExecutable $view): string {
    $total = (int) ($view->pager?->getTotalItems() ?? count($view->result));
    return (string) ($view->id() === 'tickets'
      ? $this->formatPlural($total, '1 ticket', '@count tickets')
      : $this->formatPlural($total, '1 result', '@count results'));
  }

  /**
   * Holds a listing pager's range and page-size picker for preprocessPager().
   *
   * @param \Drupal\views\ViewExecutable $view
   *   The view being rendered.
   * @param array<string, mixed> $exposed
   *   The exposed form render array; its page-size select turns hidden.
   */
  private function holdPagerExtras(ViewExecutable $view, array &$exposed): void {
    $pager = $view->pager;
    if ($pager === NULL || !$pager->usePager()) {
      return;
    }
    $element = (int) $pager->getPagerId();
    $total = (int) $pager->getTotalItems();
    $limit = (int) $pager->getItemsPerPage();
    $noun = $view->id() === 'tickets' ? (string) $this->t('tickets') : '';
    if ($total > 0 && $limit > 0) {
      $first = (int) $pager->getCurrentPage() * $limit + 1;
      $this->pagerExtras[$element]['bb_range'] = [
        '#type' => 'component',
        '#component' => 'bb_theme:collection-position',
        '#props' => ['from' => $first, 'to' => min($first + $limit - 1, $total), 'total' => $total, 'noun' => $noun],
      ];
    }
    if (!isset($exposed['items_per_page'])) {
      return;
    }
    // The form keeps the size as a hidden value, so a filter change keeps it.
    // Unset first: re-added at the end, it is never the row's first child.
    unset($exposed['items_per_page'], $view->exposed_widgets['items_per_page']);
    $exposed['items_per_page'] = $view->exposed_widgets['items_per_page'] = [
      '#type' => 'html_tag',
      '#tag' => 'input',
      '#attributes' => ['type' => 'hidden', 'name' => 'items_per_page', 'value' => (string) $limit],
      // Last: the filter row sizes its first child (the closed-rows switch).
      '#weight' => 200,
    ];
    // A listing that fits the smallest page shows no pager at all (BAKERS-466).
    $sizes = $this->pageSizes($view);
    if ($sizes !== [] && $total > min($sizes)) {
      $this->pagerExtras[$element]['bb_per_page'] = $this->perPagePicker($view, $limit, $element);
    }
  }

  /**
   * The page sizes the pager offers.
   *
   * @param \Drupal\views\ViewExecutable $view
   *   The view being rendered.
   *
   * @return array<int, int>
   *   The sizes, in their configured order.
   */
  private function pageSizes(ViewExecutable $view): array {
    return array_values(array_filter(array_map('intval', explode(',', (string) ($view->pager->options['expose']['items_per_page_options'] ?? '')))));
  }

  /**
   * The pager's "20 per page" picker: its own GET form, one submit per size.
   *
   * It sits outside the exposed form, so it carries the current query as
   * hidden inputs and each size row submits `items_per_page` (back to page 1).
   *
   * @return array<string, mixed>
   *   The picker render array.
   */
  private function perPagePicker(ViewExecutable $view, int $limit, int $element): array {
    $sizes = $this->pageSizes($view);
    $query = $view->getRequest()->query->all();
    unset($query['items_per_page'], $query['page']);
    $hidden = [];
    foreach (array_filter(explode('&', UrlHelper::buildQuery($query))) as $pair) {
      [$name, $value] = explode('=', $pair, 2) + [1 => ''];
      $hidden[] = ['name' => rawurldecode($name), 'value' => rawurldecode($value)];
    }
    $options = [];
    foreach ($sizes as $size) {
      $options[] = [
        'value' => (string) $size,
        'label' => (string) $this->t('@count per page', ['@count' => $size]),
        'selected' => $size === $limit,
      ];
    }
    return [
      '#type' => 'inline_template',
      '#template' => '<form method="get">{% for input in hidden %}<input type="hidden" name="{{ input.name }}" value="{{ input.value }}">{% endfor %}{{ picker }}</form>',
      '#context' => [
        'hidden' => $hidden,
        'picker' => [
          '#type' => 'component',
          '#component' => 'bb_theme:option_picker',
          '#props' => [
            'variant' => 'inline',
            'label' => (string) $this->t('Items per page'),
            'value_label' => (string) $this->t('@count per page', ['@count' => $limit]),
            'aria_label' => (string) $this->t('Per page. Currently @count.', ['@count' => $limit]),
            'id' => 'pager-size-' . $element,
            'open' => FALSE,
          ],
          '#slots' => [
            'options' => [
              '#type' => 'component',
              '#component' => 'bb_theme:option_list',
              '#props' => ['submit_name' => 'items_per_page', 'input_type' => 'radio', 'options' => $options],
            ],
          ],
        ],
      ],
    ];
  }

  /**
   * Gives a listing's full pager its range and the moved page-size picker.
   */
  #[Hook('preprocess_pager')]
  public function preprocessPager(array &$variables): void {
    $element = (int) ($variables['pager']['#element'] ?? 0);
    $variables += $this->pagerExtras[$element] ?? [];
    unset($this->pagerExtras[$element]);
  }

  /**
   * The number of exposed filters with a chosen value: one per chip.
   *
   * The phone "Filters · N" opener shows it. The search field and the closed
   * control are not chips, so they do not count; a multi-value filter counts
   * once, as its chip does.
   */
  private function activeCount(ViewExecutable $view): int {
    $input = $view->getExposedInput();
    $count = 0;
    foreach ($view->filter as $filter) {
      if (!$filter->isExposed() || $filter instanceof BbClosedRows) {
        continue;
      }
      $identifier = $filter->options['expose']['identifier'] ?? '';
      if ($identifier === '' || in_array($identifier, self::ELEMENTS, TRUE)) {
        continue;
      }
      $values = array_filter(
        (array) ($input[$identifier] ?? []),
        static fn ($value): bool => !in_array($value, ['', '0', 'All', NULL], TRUE),
      );
      $count += $values === [] ? 0 : 1;
    }
    return $count;
  }

  /**
   * Whether the display's Display Builder tree places the toolbar source.
   */
  private function placesToolbar(ViewExecutable $view): bool {
    $extenders = $view->display_handler->getOption('display_extenders') ?? [];
    $sources = $extenders['display_builder']['sources'] ?? [];
    return str_contains((string) json_encode($sources), '"' . ViewSearchToolbarSource::ID . '"');
  }

}
