<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\EntityReferenceSelection;

use Drupal\Core\Entity\Attribute\EntityReferenceSelection;
use Drupal\Core\Entity\Plugin\EntityReferenceSelection\DefaultSelection;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * Scopes selectable milestones to the referring ticket's project.
 *
 * As the field's own handler it also refuses a foreign one on every validated
 * write.
 */
#[EntityReferenceSelection(
  id: 'bb_milestone_in_ticket_project',
  label: new TranslatableMarkup("Milestones of the ticket's project"),
  entity_types: ['bb_milestone'],
  group: 'bb_milestone_in_ticket_project',
  weight: 0,
)]
class MilestoneInTicketProjectSelection extends DefaultSelection {

  /**
   * {@inheritdoc}
   */
  protected function buildEntityQuery($match = NULL, $match_operator = 'CONTAINS'): QueryInterface {
    $query = parent::buildEntityQuery($match, $match_operator);
    $ticket = $this->configuration['entity'] ?? NULL;
    if ($ticket instanceof BbTicketInterface) {
      // `0` is never a valid id: a ticket without a project offers nothing.
      $query->condition('project_id', $ticket->getProjectId() ?? 0);
    }
    return $query;
  }

  /**
   * {@inheritdoc}
   *
   * The stored milestone stays valid, so a ticket can move to another project;
   * BbTicket::preSave() then drops it.
   */
  public function validateReferenceableEntities(array $ids): array {
    $valid = parent::validateReferenceableEntities($ids);
    $ticket = $this->configuration['entity'] ?? NULL;
    if (!$ticket instanceof BbTicketInterface || $ticket->isNew()) {
      return $valid;
    }
    $stored = $this->entityTypeManager->getStorage('bb_ticket')->loadUnchanged($ticket->id());
    assert($stored instanceof BbTicketInterface);
    return array_merge($valid, array_diff(array_intersect($ids, [$stored->get('milestone_id')->target_id]), $valid));
  }

}
