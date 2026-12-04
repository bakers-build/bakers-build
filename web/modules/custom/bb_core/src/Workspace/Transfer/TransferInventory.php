<?php

declare(strict_types=1);

namespace Drupal\bb_core\Workspace\Transfer;

/**
 * What a workspace transfer moves, refuses and warns about.
 */
final class TransferInventory {

  /**
   * Counts per kind label, in the order the steps report them.
   *
   * @var array<string, int>
   */
  private array $counts = [];

  /**
   * Reasons the transfer cannot run.
   *
   * @var list<string|\Stringable>
   */
  private array $refusals = [];

  /**
   * Consequences the actor confirms.
   *
   * @var list<string|\Stringable>
   */
  private array $warnings = [];

  /**
   * Records how many rows of a kind the transfer moves or merges.
   */
  public function count(string $kind, int $count): self {
    $this->counts[$kind] = ($this->counts[$kind] ?? 0) + $count;
    return $this;
  }

  /**
   * Records a reason the transfer cannot run.
   */
  public function refuse(string|\Stringable $reason): self {
    $this->refusals[] = $reason;
    return $this;
  }

  /**
   * Records a consequence the actor confirms.
   */
  public function warn(string|\Stringable $warning): self {
    $this->warnings[] = $warning;
    return $this;
  }

  /**
   * Adds another inventory's counts, refusals and warnings to this one.
   */
  public function merge(self $other): self {
    foreach ($other->counts as $kind => $count) {
      $this->count($kind, $count);
    }
    array_push($this->refusals, ...$other->refusals);
    array_push($this->warnings, ...$other->warnings);
    return $this;
  }

  /**
   * Counts per kind label; kinds with nothing to move are left out.
   *
   * @return array<string, int>
   *   Counts keyed by kind label.
   */
  public function counts(): array {
    return array_filter($this->counts);
  }

  /**
   * Reasons the transfer cannot run.
   *
   * @return list<string|\Stringable>
   *   The refusals.
   */
  public function refusals(): array {
    return $this->refusals;
  }

  /**
   * Consequences the actor confirms.
   *
   * @return list<string|\Stringable>
   *   The warnings.
   */
  public function warnings(): array {
    return $this->warnings;
  }

}
