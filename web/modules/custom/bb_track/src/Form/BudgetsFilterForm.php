<?php

declare(strict_types=1);

namespace Drupal\bb_track\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Htmx\Htmx;
use Drupal\Core\Url;
use Drupal\bb_core\Form\InsightsFilterForm;
use Drupal\bb_track\Statistics\BudgetsPage;

/**
 * The filters of the Budgets tab, as one GET form.
 *
 * Works like BillingReportFilterForm: a tick swaps the list and the controls
 * it changes; without JavaScript the panel's Apply submits a plain GET.
 */
final class BudgetsFilterForm extends FormBase {

  /**
   * The controls a tick refreshes beside the list.
   */
  private const array OOB = [
    '#insights-filter-group',
    '#insights-filter-project',
    '#insights-filter-type',
    '#insights-filter-status',
    '#insights-clear',
    '#budgets-state',
    '#budgets-count',
  ];

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_track_budgets_filter';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\Core\Url|null $url
   *   The page.
   * @param string $state
   *   Either `active` or `archived`, kept across ticks.
   * @param array<string, list<string>> $filters
   *   The accepted filters.
   * @param array<string, list<array{value: string, label: string}>> $options
   *   The options by filter.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?Url $url = NULL, string $state = 'active', array $filters = [], array $options = []): array {
    $form['#method'] = 'get';
    $form['#token'] = FALSE;
    $form['#after_build'][] = [InsightsFilterForm::class, 'dropBuildFields'];
    if ($url === NULL) {
      return $form;
    }
    $form['#action'] = $url->toString();
    if ($state === 'archived') {
      $form['state'] = ['#type' => 'hidden', '#name' => 'state', '#value' => $state];
    }
    (new Htmx())
      ->get($url)
      // The search box fires change on blur; only ticks and bulk picks apply.
      ->trigger("change[target.type!='search']")
      ->target('#' . BudgetsPage::REGION_ID)
      ->select('#' . BudgetsPage::REGION_ID)
      ->swap('outerHTML')
      ->selectOob(self::OOB)
      ->pushUrl(TRUE)
      ->applyTo($form);
    $labels = [
      'group' => $this->t('Group'),
      'project' => $this->t('Project'),
      'type' => $this->t('Type'),
      'status' => $this->t('Budget status'),
    ];
    $pickers = [];
    foreach ($labels as $key => $label) {
      $pickers[$key] = InsightsFilterForm::picker($key, (string) $label, $options[$key] ?? [], $filters[$key] ?? []);
    }
    $form['filters'] = [
      '#type' => 'component',
      '#component' => 'bb_theme:zone',
      '#props' => ['inset' => 'none', 'direction' => 'row', 'gap' => 'sm'],
      '#slots' => ['content' => $pickers],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // A GET form submits to the page itself; nothing is processed here.
  }

}
