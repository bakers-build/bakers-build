<?php

declare(strict_types=1);

namespace Drupal\bb_track\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Htmx\Htmx;
use Drupal\Core\Url;
use Drupal\bb_core\Form\InsightsFilterForm;
use Drupal\bb_track\Statistics\BillingSheetListPage;

/**
 * The billing sheet list's Account and Year filters, as one GET form.
 *
 * A pick GETs the page through htmx and swaps the list plus the controls it
 * changes; without JavaScript the form is a plain GET. The page number is no
 * field, so a pick starts at the first page.
 */
final class BillingSheetFilterForm extends FormBase {

  /**
   * The controls a pick refreshes beside the list.
   */
  private const OOB_IDS = ['insights-filter-account', 'insights-filter-year', 'billing-sheet-state'];

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_track_billing_sheet_filter';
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
   * @param array<string, list<array<string, string>>> $entries
   *   The choices of `account` and `year`, each a value and a label.
   * @param array<string, string> $selected
   *   The chosen value of each.
   * @param string|null $state
   *   The state on show, kept across picks.
   * @param array<string, list<string>> $active
   *   The filters that differ from their default.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?Url $url = NULL, array $entries = [], array $selected = [], ?string $state = NULL, array $active = []): array {
    $form['#method'] = 'get';
    $form['#action'] = $url?->toString() ?? '';
    $form['#token'] = FALSE;
    $form['#after_build'][] = [InsightsFilterForm::class, 'dropBuildFields'];
    if ($url === NULL) {
      return $form;
    }
    if ($state !== NULL) {
      $form['state'] = ['#type' => 'hidden', '#name' => 'state', '#value' => $state];
    }
    (new Htmx())
      ->get($url)
      // The search box fires change on blur; only picks apply.
      ->trigger("change[target.type!='search']")
      ->target('#' . BillingSheetListPage::REGION_ID)
      ->select('#' . BillingSheetListPage::REGION_ID)
      ->swap('outerHTML')
      ->selectOob(array_map(static fn(string $id): string => '#' . $id, self::OOB_IDS))
      ->pushUrl(TRUE)
      ->applyTo($form);
    $labels = ['account' => $this->t('Account'), 'year' => $this->t('Year')];
    $pickers = [];
    foreach ($entries as $key => $list) {
      $pickers[$key] = InsightsFilterForm::picker($key, (string) $labels[$key], $list, array_filter([$selected[$key]]), TRUE);
      // A year is always selected; only another than the current one filters.
      $pickers[$key]['#props']['prominent'] = isset($active[$key]);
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
