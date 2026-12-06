<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Field\FieldWidget;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * How a picker shows what it holds: tickets by identifier, people as persons.
 */
final class PickedReferences {

  /**
   * Constructs the helper for one field.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly FieldDefinitionInterface $fieldDefinition,
  ) {}

  /**
   * The candidates' labels, a picked ticket shown by its identifier alone.
   *
   * The panel keeps "BB-1 · Title" to search by; the value and its chip name
   * the ticket the way every ticket label does.
   *
   * @param array<string, string> $options
   *   The candidates, keyed by value.
   * @param array<int, string> $values
   *   The picked values the reader may see; an unavailable one keeps its
   *   label and never reveals its identifier.
   *
   * @return array<string, string>
   *   The candidates, picked tickets relabelled.
   */
  public function labels(array $options, array $values): array {
    if ($values === [] || $this->fieldDefinition->getType() !== 'entity_reference'
      || $this->fieldDefinition->getSetting('target_type') !== 'bb_ticket') {
      return $options;
    }
    foreach ($this->entityTypeManager->getStorage('bb_ticket')->loadMultiple($values) as $id => $ticket) {
      if ($ticket instanceof BbTicketInterface && $ticket->getIdentifier() !== '' && isset($options[(string) $id])) {
        $options[(string) $id] = $ticket->getIdentifier();
      }
    }
    return $options;
  }

  /**
   * Picked people in their compact view mode: avatar and name.
   *
   * @param array<int, string> $values
   *   The picked values the reader may see.
   *
   * @return array<int, array<string, mixed>>
   *   Render arrays keyed by user id; empty for anything but users.
   */
  public function markups(array $values): array {
    if ($values === [] || $this->fieldDefinition->getType() !== 'entity_reference'
      || $this->fieldDefinition->getSetting('target_type') !== 'user') {
      return [];
    }
    $builder = $this->entityTypeManager->getViewBuilder('user');
    $markups = [];
    foreach ($this->entityTypeManager->getStorage('user')->loadMultiple($values) as $id => $account) {
      $markups[(int) $id] = $builder->view($account, 'compact');
    }
    return $markups;
  }

}
