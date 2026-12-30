<?php

declare(strict_types=1);

namespace Drupal\bb_core\Claim;

/**
 * Tells a claim what has changed in a project since the runner last asked.
 *
 * Optional: without an implementation every claim searches everything.
 */
interface ProjectChangesInterface {

  /**
   * The number that stands for everything committed so far.
   */
  public function newest(): int;

  /**
   * The entities of a project that changed after a number.
   *
   * @param int $projectId
   *   The project.
   * @param int $last
   *   A number that newest() returned earlier.
   *
   * @return array<string, list<int>>|null
   *   Entity ids by entity type id, deleted ones included; NULL when the
   *   number is too old, or was never given out, to tell.
   */
  public function changedSince(int $projectId, int $last): ?array;

}
