<?php

declare(strict_types=1);

namespace Drupal\island\Plugin\Island;

use Drupal\Core\Render\Element\StatusMessages;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\island\Attribute\Island;
use Drupal\island\IslandPluginBase;

/**
 * The page's one place for Drupal status, warning and error messages.
 *
 * A form keeps its own errors through errors(); everything else lands here,
 * on a full page as this island, in an htmx answer as outOfBand().
 */
#[Island(
  id: 'messages',
  label: new TranslatableMarkup('Messages'),
  description: new TranslatableMarkup('Displays Drupal status, warning and error messages.'),
  type: 'messages',
)]
final class Messages extends IslandPluginBase implements TrustedCallbackInterface {

  /**
   * The id of the place, the same on every page an htmx answer can reach.
   */
  public const string REGION_ID = 'island-messages';

  /**
   * {@inheritdoc}
   */
  public function build(array $data = [], array $options = []): array {
    return [
      '#type' => 'container',
      '#attributes' => ['id' => self::REGION_ID],
      'messages' => ['#type' => 'status_messages'],
    ];
  }

  /**
   * The messages an htmx answer brings, swapped into the page's place.
   *
   * @return array<string, mixed>
   *   The out-of-band fragment.
   */
  public static function outOfBand(): array {
    return [
      '#type' => 'container',
      '#attributes' => ['id' => self::REGION_ID, 'hx-swap-oob' => 'innerHTML'],
      'messages' => ['#type' => 'status_messages'],
    ];
  }

  /**
   * A form's own errors, rendered with the form.
   *
   * Not a placeholder: rendered in place it takes the errors before any
   * placeholdered place on the page, whatever their order. Safe inside a
   * form, which stamps its properties on every element.
   *
   * @return array<string, mixed>
   *   The error place.
   */
  public static function errors(): array {
    return [
      '#pre_render' => [[self::class, 'renderErrors']],
      '#weight' => -1000,
    ];
  }

  /**
   * Pre-render callback: the queued errors, taken from the queue.
   *
   * @param array<string, mixed> $element
   *   The error place.
   *
   * @return array<string, mixed>
   *   The error place with its messages.
   */
  public static function renderErrors(array $element): array {
    $element['messages'] = StatusMessages::renderMessages('error');
    if ($element['messages']['#message_list'] ?? []) {
      // One visitor's errors are never cached; an empty place may be.
      $element['#cache']['max-age'] = 0;
    }
    return $element;
  }

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['renderErrors'];
  }

}
