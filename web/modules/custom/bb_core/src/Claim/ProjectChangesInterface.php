<?php

declare(strict_types=1);

namespace Drupal\bb_core\Claim;

/**
 * Remembers what has changed in a project since a runner last asked.
 *
 * Optional: without an implementation every claim searches everything.
 *
 * Entity hooks report every save. Whoever writes a ticket, run, thread or
 * comment past its storage has to call changed(), or clients miss the change.
 */
interface ProjectChangesInterface {

  /**
   * The number that stands for everything committed so far.
   */
  public function newest(): int;

  /**
   * Reports entities that were written without their entity hooks.
   *
   * @param string $type
   *   The entity type id; one that is not remembered is ignored.
   * @param list<int> $ids
   *   The entity ids; one without a stored entity is skipped.
   */
  public function changed(string $type, array $ids): void;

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
