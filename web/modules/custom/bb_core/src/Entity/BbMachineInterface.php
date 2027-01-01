<?php

declare(strict_types=1);

namespace Drupal\bb_core\Entity;

use Drupal\Core\Entity\EntityPublishedInterface;

/**
 * Defines the interface for bakers.build machine host-capacity entities.
 *
 * A machine is the control-plane object for one physical (or logical) host.
 * Concurrent-run capacity lives here, not on each conductor. Unpublished means
 * disabled: none of its conductors gets work.
 */
interface BbMachineInterface extends BbContentEntityInterface, EntityPublishedInterface {

  /**
   * Returns the human-readable name of this machine.
   */
  public function getName(): string;

  /**
   * Sets the human-readable name of this machine.
   */
  public function setName(string $name): static;

  /**
   * Returns the host identity stem (machine-context machine_id).
   */
  public function getHostKey(): string;

  /**
   * Sets the host identity stem.
   */
  public function setHostKey(string $host_key): static;

  /**
   * Returns the maximum concurrent runs allowed on this host.
   */
  public function getMaxParallel(): int;

  /**
   * Sets the maximum concurrent runs allowed on this host.
   */
  public function setMaxParallel(int $max_parallel): static;

  /**
   * Returns the aggregated current load of online conductors on this host.
   */
  public function getCurrentLoad(): int;

  /**
   * Sets the aggregated current load.
   */
  public function setCurrentLoad(int $current_load): static;

  /**
   * Counts the tickets that hold a place on this machine, read fresh.
   */
  public function getTicketsTaken(): int;

  /**
   * Returns whether others may assign this machine's conductors.
   *
   * @return string
   *   `allow` or `forbid`.
   */
  public function getAssignment(): string;

  /**
   * Returns the local user SSH signs in as over the private network.
   *
   * @return string
   *   The user name, `bakers` when none is set.
   */
  public function getSshUser(): string;

  /**
   * The address that works without the private network, NULL without one.
   */
  public function getDirectUrl(): ?string;

  /**
   * The SSH address in the private network, NULL while it is not in there.
   */
  public function getPrivateUrl(): ?string;

}
