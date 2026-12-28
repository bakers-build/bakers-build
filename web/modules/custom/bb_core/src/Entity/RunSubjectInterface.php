<?php

declare(strict_types=1);

namespace Drupal\bb_core\Entity;

/**
 * What a run works on.
 *
 * The shared claim, run and access logic knows its subject only by this
 * interface; everything else stays with the implementing entity.
 */
interface RunSubjectInterface extends BbContentEntityInterface {

  /**
   * Returns the entity ID of the project this subject belongs to, or NULL.
   *
   * @return int|null
   *   The project entity ID, or NULL if not set.
   */
  public function getProjectId(): ?int;

  /**
   * The bb_run field that points at this subject.
   */
  public function getRunField(): string;

  /**
   * The bb_run bundle of this subject's runs.
   */
  public function getRunBundle(): string;

  /**
   * The value a run started now stores as its `state_at_start`.
   *
   * A run ends once this value differs from the stored one.
   */
  public function getRunStartState(): string;

}
