<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * The fields a closed ticket still lets through its freeze.
 */
final class ClosedTicketFields {

  /**
   * The reaper's cleanup fields, keyed by `cleaned_up`.
   *
   * `cleaned_up` always; `metrics` only until teardown, so the reaper can
   * record the merge-request measurement first.
   *
   * @var array<int, array<string>>
   */
  private const WRITABLE = [
    0 => ['cleaned_up', 'metrics'],
    1 => ['cleaned_up'],
  ];

  /**
   * Billing and provenance data, often filled in after the work is done.
   *
   * @var array<string>
   */
  private const EDITABLE = ['time_estimate', 'origin'];

  /**
   * Whether the reaper may still write this field.
   */
  public static function isWritable(string $field, BbTicketInterface $ticket): bool {
    return in_array($field, self::WRITABLE[(int) $ticket->isCleanedUp()], TRUE);
  }

  /**
   * Whether this field stays editable under the account's ordinary right.
   *
   * Only in a terminal state: a save of a closed non-terminal row cancels it.
   */
  public static function isEditable(string $field, bool $terminal): bool {
    return $terminal && in_array($field, self::EDITABLE, TRUE);
  }

  /**
   * Whether the freeze lets this field through to the other gates.
   */
  public static function isOpen(string $field, BbTicketInterface $ticket, bool $terminal): bool {
    return self::isWritable($field, $ticket) || self::isEditable($field, $terminal);
  }

}
