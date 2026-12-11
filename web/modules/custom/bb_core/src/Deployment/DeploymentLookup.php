<?php

declare(strict_types=1);

namespace Drupal\bb_core\Deployment;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * Reads deployment rows and completed target environments for the web UI.
 */
final class DeploymentLookup {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * The accessible work tickets a deployment carries in its own project.
   */
  public function carriedCount(BbTicketInterface $deployment): int {
    $carried = array_column($deployment->get('referenced_tickets')->getValue(), 'target_id');
    if ($carried === []) {
      return 0;
    }
    $query = $this->entityTypeManager->getStorage('bb_ticket')->getQuery()->accessCheck(TRUE)
      ->condition('id', $carried, 'IN')
      ->condition('project_id', $deployment->get('project_id')->target_id);
    $query->condition($query->orConditionGroup()
      ->notExists('ticket_type')
      ->condition('ticket_type.entity.name', 'ship', '<>'));
    return (int) $query->count()->execute();
  }

  /**
   * The given tickets that an accessible closed deployment carries.
   *
   * @param list<int|string> $ids
   *   Ticket ids.
   *
   * @return list<int>
   *   The deployed ones among them.
   */
  public function deployedAmong(array $ids): array {
    if ($ids === []) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('bb_ticket');
    $deployments = $storage->getQuery()->accessCheck(TRUE)
      ->condition('referenced_tickets', $ids, 'IN')
      ->condition('ticket_type.entity.name', 'ship')
      ->condition('closed', TRUE)
      ->execute();
    $carried = [];
    foreach ($storage->loadMultiple($deployments) as $deployment) {
      if ($deployment instanceof BbTicketInterface) {
        $carried = [...$carried, ...array_column($deployment->get('referenced_tickets')->getValue(), 'target_id')];
      }
    }
    return array_values(array_intersect(array_map('intval', $ids), array_map('intval', $carried)));
  }

  /**
   * Distinct environments of accessible closed deployments, oldest first.
   *
   * @return list<string>
   *   Environment labels.
   */
  public function deployedEnvironments(BbTicketInterface $ticket): array {
    return $this->deployedEnvironmentsMultiple([$ticket])[(int) $ticket->id()] ?? [];
  }

  /**
   * Reads one board batch with one deployment query, including other projects.
   *
   * @param list<\Drupal\bb_core\Entity\BbTicketInterface> $tickets
   *   Board tickets.
   *
   * @return array<int, list<string>>
   *   Environment labels keyed by ticket id.
   */
  public function deployedEnvironmentsMultiple(array $tickets): array {
    $result = [];
    foreach ($tickets as $ticket) {
      if (!$ticket->isNew()) {
        $result[(int) $ticket->id()] = [];
      }
    }
    if ($result === []) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('bb_ticket');
    $ids = $storage->getQuery()->accessCheck(TRUE)
      ->condition('referenced_tickets', array_keys($result), 'IN')
      ->condition('ticket_type.entity.name', 'ship')
      ->condition('closed', TRUE)
      ->sort('created', 'ASC')->sort('id', 'ASC')->execute();
    foreach ($storage->loadMultiple($ids) as $deployment) {
      assert($deployment instanceof BbTicketInterface);
      $labels = $this->environmentLabels($deployment);
      foreach ($deployment->get('referenced_tickets')->getValue() as $reference) {
        $id = (int) $reference['target_id'];
        if (isset($result[$id])) {
          $result[$id] = array_values(array_unique([...$result[$id], ...$labels]));
        }
      }
    }
    return $result;
  }

  /**
   * Target names in field order.
   *
   * @return list<string>
   *   Environment labels.
   */
  public function environmentLabels(BbTicketInterface $deployment): array {
    $labels = [];
    foreach ($deployment->get('environments')->referencedEntities() as $environment) {
      $labels[] = (string) $environment->label();
    }
    return array_values(array_unique($labels));
  }

}
