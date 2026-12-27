<?php

declare(strict_types=1);

namespace Drupal\bb_run_subject_test;

use Drupal\bb_core\Claim\RunClaimServiceBase;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\RunSubjectInterface;

/**
 * Claims test subjects: every one in the runner's project is eligible.
 *
 * @extends \Drupal\bb_core\Claim\RunClaimServiceBase<\Drupal\bb_run_subject_test\Entity\TestSubject>
 */
final class TestSubjectClaimService extends RunClaimServiceBase {

  /**
   * {@inheritdoc}
   */
  protected function noun(): string {
    return 'test subject';
  }

  /**
   * {@inheritdoc}
   */
  protected function lockName(RunSubjectInterface $subject): string {
    return 'bb_claim_test_subject:' . $subject->id();
  }

  /**
   * {@inheritdoc}
   */
  protected function candidates(BbConductorInterface $conductor, int $project_id, array $exclude): array {
    /** @var array<\Drupal\bb_run_subject_test\Entity\TestSubject> $subjects */
    $subjects = $this->entityTypeManager->getStorage('bb_test_subject')
      ->loadByProperties(['project_id' => $project_id]);
    return array_values($subjects);
  }

  /**
   * {@inheritdoc}
   */
  protected function assertEligible(RunSubjectInterface $subject, BbConductorInterface $conductor): void {
    $this->assertProjectMatch($subject, $conductor);
    $this->assertOwnerAccess($subject, $conductor);
  }

}
