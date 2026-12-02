<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Field\FieldWidget;

use Drupal\bb_core\Element\Time;
use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Field\Attribute\FieldWidget;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\WidgetBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Edits a duration stored in seconds as whole hours or H:MM.
 *
 * Empty and 0 store nothing: an unset duration is NULL, never zero.
 */
#[FieldWidget(
  id: 'bb_duration',
  label: new TranslatableMarkup('Duration (hours:minutes)'),
  field_types: ['integer'],
)]
final class DurationWidget extends WidgetBase {

  /**
   * {@inheritdoc}
   */
  public function formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state): array {
    $seconds = (int) ($items[$delta]->value ?? 0);
    // The field's own description counts seconds; the input takes hours.
    $element['value'] = ['#description' => $this->t('Whole hours or hours:minutes, for example 6 or 6:30.')] + $element + [
      '#type' => 'bb_time',
      '#mode' => 'duration',
      '#default_value' => $seconds ? sprintf('%d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60)) : '',
      // The integer column's upper bound.
      '#maximum' => 2147483647,
      '#stored_seconds' => $seconds,
      '#element_validate' => [[Time::class, 'validateTime'], [self::class, 'keepStoredSeconds']],
      '#size' => 6,
    ];
    return $element;
  }

  /**
   * Keeps the stored seconds while the shown text is left unchanged.
   *
   * Every save of the form submits the input, so without this a save of
   * another field would round the estimate down to whole minutes. Other text,
   * such as 0 typed over a shown 0:00, is stored as typed.
   *
   * @param array<string, mixed> $element
   *   The duration input.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function keepStoredSeconds(array &$element, FormStateInterface $form_state): void {
    $stored = (int) $element['#stored_seconds'];
    // The raw text: #value is normalized, so a typed 0 would read as 0:00.
    $typed = trim((string) NestedArray::getValue($form_state->getUserInput(), $element['#parents']));
    if ($stored % 60 !== 0 && $typed === $element['#default_value']) {
      $form_state->setValueForElement($element, $stored);
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<int, array<string, mixed>> $values
   *   The submitted items.
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<int, array<string, mixed>>
   *   The items in seconds.
   */
  public function massageFormValues(array $values, array $form, FormStateInterface $form_state): array {
    foreach ($values as &$value) {
      // bb_time has refused invalid text already; kept seconds are an integer.
      $raw = $value['value'] ?? '';
      $value['value'] = (is_int($raw) ? $raw : Time::parse($raw)) ?: NULL;
    }
    return $values;
  }

}
