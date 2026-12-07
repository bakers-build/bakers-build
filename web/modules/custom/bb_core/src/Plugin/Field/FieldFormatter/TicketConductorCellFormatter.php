<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Field\FieldFormatter;

use Drupal\bb_core\Claim\TicketStallReason;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The conductor column: a machine's LEASE on the record.
 *
 * On a run the cell is the claim badge: `tone: lease`, `mono`, and a `lock`
 * icon. On a ticket it is the runner line under the assignee.
 */
#[FieldFormatter(
  id: 'bb_ticket_conductor_cell',
  label: new TranslatableMarkup('Table cell: lease badge'),
  description: new TranslatableMarkup("The referenced runner: a ticket's faint runner line, or a run's lease badge."),
  field_types: ['entity_reference'],
)]
final class TicketConductorCellFormatter extends TicketReferenceCellFormatterBase {

  /**
   * {@inheritdoc}
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $record = $items->getEntity();
    if ($record instanceof BbTicketInterface && $items instanceof EntityReferenceFieldItemListInterface) {
      return $this->runnerLine($items, $record, $langcode);
    }
    $elements = [];
    foreach ($this->getEntitiesToView($items, $langcode) as $delta => $entity) {
      $elements[$delta] = $this->cellElement([
        'kind' => 'badge',
        'label' => (string) $entity->label(),
        'tone' => 'lease',
        'mono' => TRUE,
        'icon' => 'lock',
      ]);
    }
    return $elements;
  }

  /**
   * A ticket's runner line under its assignee, as the ticket list draws it.
   *
   * The runner's name in faint text, or "No runner"; a runner problem (no
   * access, failing) follows it in critical text. Frozen and blocked are chips
   * in the state column, so they are not repeated here (BAKERS-466).
   *
   * @param \Drupal\Core\Field\EntityReferenceFieldItemListInterface $items
   *   The conductor field.
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param string $langcode
   *   The language.
   *
   * @return array<int, array<string, mixed>>
   *   One stack cell.
   */
  private function runnerLine(EntityReferenceFieldItemListInterface $items, BbTicketInterface $ticket, string $langcode): array {
    $cache = TicketStallReason::cacheability($ticket)->addCacheContexts(['user']);
    $line = [];
    foreach ($this->getEntitiesToView($items, $langcode) as $entity) {
      $line[] = ['kind' => 'text', 'value' => (string) $entity->label(), 'emphasis' => 'faint'];
      $cache->addCacheableDependency($entity);
    }
    $reason = (string) $ticket->get('stall_reason')->value;
    if ($line === [] && !$ticket->isClosed() && $reason !== '') {
      $line[] = ['kind' => 'text', 'value' => (string) new TranslatableMarkup('No runner'), 'emphasis' => 'faint'];
    }
    if (in_array($reason, ['conductor no access', 'failing'], TRUE)) {
      $line[] = ['kind' => 'text', 'value' => TicketStallReason::label($reason), 'emphasis' => 'critical'];
    }
    if ($line === []) {
      return [];
    }
    $element = $this->cellElement(['kind' => 'stack', 'lines' => [$line]]);
    $cache->applyTo($element);
    return [0 => $element];
  }

}
