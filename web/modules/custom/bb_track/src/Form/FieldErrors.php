<?php

declare(strict_types=1);

namespace Drupal\bb_track\Form;

use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\Security\TrustedCallbackInterface;

/**
 * Shows validation errors at their fields instead of above the form.
 */
final class FieldErrors implements TrustedCallbackInterface {

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['keepAtFields'];
  }

  /**
   * Leaves the errors of `#bb_inline_error` elements to their fields.
   *
   * The presenter of form elements prints such an error under its control;
   * this ties it to the control and drops it from the messages. Runs before
   * the messages render: as the hull's `prepare` in a dialog, else as the
   * form's pre-render callback.
   *
   * @param array<string, mixed> $form
   *   The validated form.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public static function keepAtFields(array $form): array {
    $shown = self::describeErrors($form);
    $messenger = \Drupal::messenger();
    foreach ($messenger->deleteByType(MessengerInterface::TYPE_ERROR) as $message) {
      if (!in_array((string) $message, $shown, TRUE)) {
        $messenger->addError($message);
      }
    }
    return $form;
  }

  /**
   * Points each refused control at its error line.
   *
   * @param array $element
   *   An element with its children.
   *
   * @return list<string>
   *   The errors shown at their fields.
   */
  private static function describeErrors(array &$element): array {
    $shown = [];
    if (!empty($element['#bb_inline_error']) && !empty($element['#errors'])) {
      $described = $element['#attributes']['aria-describedby'] ?? '';
      $error_id = $element['#id'] . '--error';
      if (!str_contains($described, $error_id)) {
        $element['#attributes']['aria-describedby'] = trim($described . ' ' . $error_id);
      }
      $shown[] = (string) $element['#errors'];
    }
    foreach (Element::children($element) as $key) {
      $shown = [...$shown, ...self::describeErrors($element[$key])];
    }
    return $shown;
  }

}
