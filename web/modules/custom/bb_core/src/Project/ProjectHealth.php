<?php

declare(strict_types=1);

namespace Drupal\bb_core\Project;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_core\Ticket\TicketHealth;
use Drupal\bb_core\Entity\BbProjectInterface;

/**
 * Names the open tickets of a project where a person has to act now.
 *
 * Reads stored health with the viewer's access scope.
 */
final class ProjectHealth {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * The open unhealthy tickets of a project the current user may view.
   */
  public function unhealthyCount(BbProjectInterface $project): int {
    return (int) $this->entityTypeManager->getStorage('bb_ticket')->getQuery()->accessCheck(TRUE)
      ->condition('project_id', $project->id())->condition('closed', 0)
      ->condition('health', TicketHealth::UNHEALTHY, 'IN')->count()->execute();
  }

  /**
   * The intake and working counts the Board columns show, unfiltered.
   *
   * Read from the ticket index, which narrows to the current user's scope.
   *
   * @return array{intake: int, working: int}
   *   Tickets per work state.
   */
  public function workStateCounts(BbProjectInterface $project): array {
    $counts = ['intake' => 0, 'working' => 0];
    $index = $this->entityTypeManager->getStorage('search_api_index')->load('bb_tickets');
    if ($index === NULL) {
      return $counts;
    }
    $query = $index->query();
    $query->addCondition('project_id', $project->id());
    $facet = [
      'field' => 'work_state',
      'limit' => 0,
      'min_count' => 1,
      'missing' => FALSE,
      'operator' => 'and',
    ];
    $query->setOption('search_api_facets', ['work_state' => $facet]);
    $query->range(0, 1);
    $rows = $query->execute()->getExtraData('search_api_facets', [])['work_state'] ?? [];
    foreach ($rows as $row) {
      $state = trim((string) $row['filter'], '"');
      if (isset($counts[$state])) {
        $counts[$state] = (int) $row['count'];
      }
    }
    return $counts;
  }

}
