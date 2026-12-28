<?php

declare(strict_types=1);

namespace Drupal\bb_core\Entity;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;

/**
 * A run that works on a ticket.
 */
final class TicketRun extends BbRun {

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The run entity type.
   * @param string $bundle
   *   This kind of run.
   * @param array<string, \Drupal\Core\Field\FieldDefinitionInterface> $base_field_definitions
   *   The fields every run has.
   */
  public static function bundleFieldDefinitions(EntityTypeInterface $entity_type, $bundle, array $base_field_definitions): array {
    $ticket = clone $base_field_definitions['ticket_id'];
    assert($ticket instanceof BaseFieldDefinition);
    return ['ticket_id' => $ticket->setRequired(TRUE)];
  }

  /**
   * {@inheritdoc}
   */
  public function getSubject(): ?RunSubjectInterface {
    return $this->getTicket();
  }

  /**
   * Returns the entity ID of the ticket this run is processing, or NULL.
   */
  public function getTicketId(): ?int {
    $value = $this->get('ticket_id')->target_id;
    return is_numeric($value) ? (int) $value : NULL;
  }

  /**
   * Returns the loaded ticket entity for this run, or NULL if absent.
   */
  public function getTicket(): ?BbTicketInterface {
    $entity = $this->get('ticket_id')->entity;
    return $entity instanceof BbTicketInterface ? $entity : NULL;
  }

  /**
   * {@inheritdoc}
   *
   * Nested canonical and overlay templates need `{bb_ticket}`. The parent
   * only fills the workspace slug and this entity's own slot.
   */
  protected function urlRouteParameters($rel) {
    $parameters = parent::urlRouteParameters($rel);
    $template = $this->getEntityType()->getLinkTemplate($rel);
    if (!is_string($template) || !str_contains($template, '{bb_ticket}')) {
      return $parameters;
    }
    $ticket = $this->getTicket();
    if ($ticket === NULL) {
      return $parameters;
    }
    $reference = $ticket->getIdentifier();
    $parameters['bb_ticket'] = $reference !== '' ? mb_strtolower($reference) : $ticket->id();
    return $parameters;
  }

}
