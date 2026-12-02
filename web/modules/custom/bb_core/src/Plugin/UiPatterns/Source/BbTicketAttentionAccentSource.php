<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;

/**
 * The row rail of an unhealthy ticket: `critical` for red, else `attention`.
 */
#[Source(
  id: 'bb_ticket_attention_accent',
  label: new TranslatableMarkup('[bakers.build] Ticket attention accent'),
  description: new TranslatableMarkup("The list-item accent of the ticket's stored health."),
  prop_types: ['string'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_ticket', label: new TranslatableMarkup('Ticket'), required: TRUE),
  ],
)]
final class BbTicketAttentionAccentSource extends SourcePluginBase {

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    try {
      $ticket = $this->getContextValue('entity');
    }
    catch (\Exception) {
      return '';
    }
    if (!$ticket instanceof BbTicketInterface) {
      return '';
    }
    return $ticket->get('health')->value === 'critical' ? 'critical' : 'attention';
  }

}
