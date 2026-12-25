<?php

declare(strict_types=1);

namespace Drupal\bb_core\Claim;

/**
 * Captures the authoritative budget observed while holding the machine lock.
 */
final class MachineCapacityException extends ClaimConflictException {

  /**
   * Constructs a capacity refusal.
   *
   * @param int $occupancy
   *   Tickets holding a place on the machine at the admission check.
   * @param int $capacity
   *   The machine's number of places.
   */
  public function __construct(
    public readonly int $occupancy,
    public readonly int $capacity,
  ) {
    parent::__construct('claim_conflict: machine at capacity');
  }

}
