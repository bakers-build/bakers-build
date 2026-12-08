<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Field\FieldFormatter;

use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\state_machine\Plugin\Field\FieldType\StateItemInterface;

/**
 * The ticket state a run started in, as its workflow label ("Working").
 */
#[FieldFormatter(
  id: 'bb_run_step',
  label: new TranslatableMarkup('Run step label'),
  field_types: ['string'],
)]
final class BbRunStepFormatter extends FormatterBase {

  /**
   * {@inheritdoc}
   */
  public static function isApplicable(FieldDefinitionInterface $field_definition): bool {
    return $field_definition->getTargetEntityTypeId() === 'bb_run' && $field_definition->getName() === 'state_at_start';
  }

  /**
   * {@inheritdoc}
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $run = $items->getEntity();
    $state = $run instanceof BbRunInterface ? $run->getTicket()?->get('state')->first() : NULL;
    $workflow = $state instanceof StateItemInterface ? ($state->getWorkflow() ?: NULL) : NULL;
    $elements = [];
    foreach ($items as $delta => $item) {
      $id = $item->getString();
      $elements[$delta] = ['#plain_text' => $workflow?->getState($id)?->getLabel() ?? $id];
    }
    return $elements;
  }

}
