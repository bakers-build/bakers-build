<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Field\FieldFormatter;

use Drupal\bb_core\Claim\TicketStallReason;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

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
   * Counts how long a run has been stalled.
   */
  protected TimeInterface $time;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->time = $container->get('datetime.time');
    return $instance;
  }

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
   * The runner's name in faint mono text, or "No runner"; a run or runner
   * problem (stalled, offline, failed, no access, failing) follows it after a
   * " · " in attention red. Frozen and blocked are chips in the state column,
   * so they are not repeated here.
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
      $line[] = ['kind' => 'text', 'value' => (string) $entity->label(), 'emphasis' => 'faint', 'mono' => TRUE];
      $cache->addCacheableDependency($entity);
    }
    $reason = (string) $ticket->get('stall_reason')->value;
    if ($line === [] && !$ticket->isClosed() && $reason !== '') {
      $line[] = ['kind' => 'text', 'value' => (string) new TranslatableMarkup('No runner'), 'emphasis' => 'faint'];
    }
    $status = $ticket->isClosed() ? NULL : $this->runStatus($ticket, $reason);
    if ($status !== NULL) {
      if ($line !== []) {
        $line[] = ['kind' => 'text', 'value' => '·', 'emphasis' => 'faint'];
      }
      $line[] = ['kind' => 'text', 'value' => $status, 'tone' => 'attention'];
      // "stalled 8 h" counts hours.
      $cache->mergeCacheMaxAge(3600);
    }
    if ($line === []) {
      return [];
    }
    $element = $this->cellElement(['kind' => 'stack', 'lines' => [$line]]);
    $cache->applyTo($element);
    return [0 => $element];
  }

  /**
   * The short status of a run or runner that needs action, or NULL.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param string $reason
   *   Its stall reason.
   *
   * @return string|null
   *   E.g. "stalled 8 h", "offline", "failed".
   */
  private function runStatus(BbTicketInterface $ticket, string $reason): ?string {
    if (in_array($reason, ['conductor no access', 'failing'], TRUE)) {
      return TicketStallReason::label($reason);
    }
    $moved = (int) $ticket->get('health_moved')->value;
    return match ((string) $ticket->get('health_reason')->value) {
      'run_stalled' => (string) new TranslatableMarkup('stalled @count h', [
        '@count' => intdiv(max(0, $this->time->getRequestTime() - $moved), 3600),
      ]),
      'conductor_offline' => (string) new TranslatableMarkup('offline'),
      'run_failed' => (string) new TranslatableMarkup('failed'),
      default => NULL,
    };
  }

}
