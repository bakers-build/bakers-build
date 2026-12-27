<?php

declare(strict_types=1);

namespace Drupal\bb_core\Claim;

use Drupal\bb_core\Conductor\ConductorOwnerAccess;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\RunSubjectInterface;

/**
 * The project checks every kind of claim rules shares.
 */
final class ClaimProjectGuard {

  public function __construct(
    private readonly ConductorOwnerAccess $ownerAccess,
  ) {
  }

  /**
   * Validates that the subject and conductor belong to the same project.
   *
   * @throws \Drupal\bb_core\Claim\ClaimConflictException
   *   Thrown when the projects differ or the subject has no project.
   */
  public function assertProjectMatch(RunSubjectInterface $subject, BbConductorInterface $conductor, string $noun): void {
    $subject_project = $subject->getProjectId();
    $conductor_project = $conductor->get('project_id')->target_id;
    if ($subject_project === NULL || !is_numeric($conductor_project)) {
      throw new ClaimConflictException('claim_conflict: ' . $noun . ' or runner has no project.');
    }
    if ($subject_project !== (int) $conductor_project) {
      throw new ClaimConflictException('claim_conflict: runner project mismatch.');
    }
  }

  /**
   * Refuses a conductor whose owner cannot work in the subject's project.
   *
   * @throws \Drupal\bb_core\Claim\ClaimConflictException
   *   Thrown when the owner has no access to the project.
   */
  public function assertOwnerAccess(RunSubjectInterface $subject, BbConductorInterface $conductor): void {
    if (!$this->ownerAccess->ownerHasAccess($conductor, (int) $subject->getProjectId())) {
      throw new ClaimConflictException('claim_conflict: runner owner has no access to the project.');
    }
  }

}
