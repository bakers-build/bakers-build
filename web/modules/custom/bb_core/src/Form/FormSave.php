<?php

declare(strict_types=1);

namespace Drupal\bb_core\Form;

use Drupal\Core\Htmx\Htmx;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * Saves a form in place over htmx, explicitly or on every change.
 *
 * The POST swaps this form only; a second save while one is in flight is
 * dropped, not queued. An autosaving form answers at the changed field:
 * form-save.js shows "Saving…" there while the request is in flight and
 * "Not saved." when it fails; the answer draws "Saved" or the refusal.
 */
final class FormSave {

  /**
   * Makes the form save in place.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Url $url
   *   The route the form posts to.
   * @param bool $autosave
   *   Whether each change saves itself.
   *
   * @return array<string, mixed>
   *   The form, saving in place.
   */
  public static function apply(array $form, Url $url, bool $autosave): array {
    $form['#action'] = $url->toString();
    $form['#attributes']['data-form-save'] = '';
    $form['#attached']['library'][] = 'bb_core/form_save';
    (new Htmx())->post($url)->onlyMainContent()->swap('outerHTML ignoreTitle:true')
      ->trigger('submit')->applyTo($form);
    $form['#attributes']['data-hx-target'] = 'this';
    $form['#attributes']['data-hx-select'] = 'form[data-form-save]';
    $form['#attributes']['data-hx-sync'] = 'this:drop';
    $form['#attributes']['data-hx-push-url'] = 'false';
    $form['#attributes']['data-hx-select-oob'] = 'unset';
    // The form's own request settings, not its links': a sub-ticket link in
    // the form navigates like any other link instead of swapping the form.
    $form['#attributes']['data-hx-disinherit'] = '*';
    // Filled by form-save.js only when the request itself fails; a completed
    // save or a validation error reports through the messages below.
    $form['save_status'] = [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#attributes' => ['role' => 'alert', 'hidden' => 'hidden', 'data-form-save-status' => ''],
      '#value' => '',
      '#weight' => -1001,
    ];
    $form['messages'] = ['#type' => 'status_messages', '#weight' => -1000];
    if (!$autosave) {
      return $form;
    }
    $form['#attributes']['data-form-autosave'] = '';
    foreach (['saving' => NULL, 'refused' => new TranslatableMarkup('Not saved.')] as $state => $label) {
      $form['autosave_' . $state] = [
        '#type' => 'html_tag',
        '#tag' => 'template',
        '#attributes' => ['data-autosave-state' => $state],
        'status' => [
          '#type' => 'component',
          '#component' => 'bb_theme:save-status',
          '#props' => ['state' => $state] + ($label ? ['label' => (string) $label] : []),
        ],
      ];
    }
    return $form;
  }

}
