<?php

declare(strict_types=1);

namespace Drupal\bb_track\Hook;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_track\Field\TimeLoggedItemList;

/**
 * The time logged against a ticket, the inspector's Spent row.
 */
final class TicketSpentHooks {

  /**
   * Implements hook_entity_base_field_info().
   *
   * Computed and internal: JSON:API never computes it per ticket.
   *
   * @return array<string, \Drupal\Core\Field\BaseFieldDefinition>
   *   The field on bb_ticket.
   */
  #[Hook('entity_base_field_info')]
  public function fields(EntityTypeInterface $entity_type): array {
    if ($entity_type->id() !== 'bb_ticket') {
      return [];
    }
    return [
      'time_logged' => BaseFieldDefinition::create('integer')
        ->setLabel(new TranslatableMarkup('Time logged'))
        ->setDescription(new TranslatableMarkup('Seconds of the unvoided worklogs on the ticket.'))
        ->setComputed(TRUE)
        ->setClass(TimeLoggedItemList::class)
        ->setInternal(TRUE),
    ];
  }

}
