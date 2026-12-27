<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * Names the week grid's "project:ticket" rows as far as the viewer may see.
 */
final class WeekRowLabels {

  use StringTranslationTrait;

  /**
   * Constructs the labels.
   */
  public function __construct(
    private EntityTypeManagerInterface $entities,
    private WorklogCalendar $calendar,
  ) {}

  /**
   * The row label: ticket title over key, project and customer.
   *
   * Without a ticket the project leads over "No ticket" and the customer.
   *
   * @return array{kind: string, lines: list<list<array<string, string>>>}
   *   Stack cell of bb_theme:table.
   */
  public function cell(string $row_key): array {
    [$project, $ticket] = $this->rowTargets($row_key);
    if ($project === NULL) {
      return self::stack((string) $this->t('Unresolved project'));
    }
    $customer = $project->get('group_id')->entity?->label();
    if ($ticket === NULL) {
      $facts = array_filter([(string) $this->t('No ticket'), $customer]);
      return self::stack((string) $project->label(), [implode(' · ', $facts)]);
    }
    $place = implode(' · ', array_filter([$project->label(), $customer]));
    return $ticket === FALSE
      ? self::stack((string) $this->t('Unresolved ticket'), [$place])
      : self::stack((string) $ticket->label(), [$place], (string) $ticket->getIdentifier());
  }

  /**
   * A two-line label.
   *
   * @param string $title
   *   The first line.
   * @param list<string> $facts
   *   The second line's text, if any.
   * @param string $key
   *   A ticket key leading the second line.
   *
   * @return array{kind: string, lines: list<list<array<string, string>>>}
   *   Stack cell of bb_theme:table.
   */
  private static function stack(string $title, array $facts = [], string $key = ''): array {
    $line = array_map(static fn (string $fact): array => [
      'kind' => 'text',
      'value' => $fact,
      'emphasis' => 'faint',
    ], $facts);
    if ($key !== '') {
      array_unshift($line, ['kind' => 'mono', 'value' => $key], ['kind' => 'text', 'value' => '·', 'emphasis' => 'faint']);
    }
    return [
      'kind' => 'stack',
      'lines' => array_values(array_filter([[['kind' => 'text', 'value' => $title, 'emphasis' => 'strong']], $line])),
    ];
  }

  /**
   * Project and ticket of a row, as far as the viewer may see them.
   *
   * @return array{0: ?\Drupal\bb_core\Entity\BbProjectInterface, 1: \Drupal\bb_core\Entity\BbTicketInterface|false|null}
   *   The project or NULL; the ticket, FALSE when unresolved, NULL for none.
   */
  private function rowTargets(string $row_key): array {
    [$project_id, $ticket_id] = array_map('intval', explode(':', $row_key));
    $project = $this->entities->getStorage('bb_project')->load($project_id);
    $ticket = $ticket_id > 0 ? $this->entities->getStorage('bb_ticket')->load($ticket_id) : NULL;
    return [
      $project instanceof BbProjectInterface && $project->access('view') ? $project : NULL,
      $ticket_id === 0 ? NULL : ($ticket instanceof BbTicketInterface && $ticket->access('view') ? $ticket : FALSE),
    ];
  }

  /**
   * The "Customer · Project · KEY-1 Title" text that sorts and names a row.
   */
  public function name(string $row_key): string {
    [$project, $ticket] = $this->rowTargets($row_key);
    if ($project === NULL) {
      return (string) $this->t('Unresolved project');
    }
    $label = $this->calendar->projectLabel($project);
    return $ticket === NULL
      ? $label
      : $label . ' · ' . ($ticket === FALSE ? (string) $this->t('Unresolved ticket') : $this->calendar->ticketLabel($ticket));
  }

}
