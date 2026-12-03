<?php

declare(strict_types=1);

namespace Drupal\bb_core\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\bb_core\Ticket\OriginUrl;

/**
 * Checks a ticket form's origin widget before the entity is built.
 */
trait OriginFormTrait {

  /**
   * Trims a changed origin and refuses anything but an absolute http(s) URL.
   *
   * An unchanged value passes, so an older unchecked origin never blocks saving
   * the other fields.
   */
  protected function validateOrigin(FormStateInterface $form_state): void {
    $origin = $form_state->getValue(['origin', 0, 'value']);
    if (!is_string($origin) || $origin === (string) $this->entity->get('origin')->value) {
      return;
    }
    try {
      $form_state->setValue(['origin', 0, 'value'], OriginUrl::clean($origin));
    }
    catch (\InvalidArgumentException) {
      $form_state->setValue(['origin', 0, 'value'], trim($origin));
      $form_state->setErrorByName('origin][0][value', $this->t('Enter a full http or https URL.'));
    }
  }

}
