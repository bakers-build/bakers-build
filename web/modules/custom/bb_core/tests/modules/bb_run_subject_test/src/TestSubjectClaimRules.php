<?php

declare(strict_types=1);

namespace Drupal\bb_run_subject_test;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_core\Claim\ClaimProjectGuard;
use Drupal\bb_core\Claim\RunClaimRulesInterface;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\RunSubjectInterface;

/**
 * The rules of test subjects: every one in the runner's project is eligible.
 *
 * @implements \Drupal\bb_core\Claim\RunClaimRulesInterface<\Drupal\bb_run_subject_test\Entity\TestSubject>
 */
final class TestSubjectClaimRules implements RunClaimRulesInterface {

  /**
   * Whether the step after run creation fails.
   */
  public bool $failAfterRunCreated = FALSE;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ClaimProjectGuard $projectGuard,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function subjectType(): string {
    return 'bb_test_subject';
  }

  /**
   * {@inheritdoc}
   */
  public function noun(): string {
    return 'test subject';
  }

  /**
   * {@inheritdoc}
   */
  public function lockName(RunSubjectInterface $subject): string {
    return 'bb_claim_test_subject:' . $subject->id();
  }

  /**
   * {@inheritdoc}
   */
  public function candidates(BbConductorInterface $conductor, int $project_id, array $exclude, ?array $changed = NULL): array {
    /** @var array<\Drupal\bb_run_subject_test\Entity\TestSubject> $subjects */
    $subjects = $this->entityTypeManager->getStorage('bb_test_subject')
      ->loadByProperties(['project_id' => $project_id]);
    return array_values($subjects);
  }

  /**
   * {@inheritdoc}
   */
  public function assertEligible(RunSubjectInterface $subject, BbConductorInterface $conductor, bool $follows_thread_labels): void {
    $this->projectGuard->assertProjectMatch($subject, $conductor, $this->noun());
    $this->projectGuard->assertOwnerAccess($subject, $conductor);
  }

  /**
   * {@inheritdoc}
   */
  public function acquireExtraLock(RunSubjectInterface $subject, BbConductorInterface $conductor): ?string {
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function runCreated(RunSubjectInterface $subject, BbRunInterface $run, BbConductorInterface $conductor): void {
    if ($this->failAfterRunCreated) {
      throw new \RuntimeException('the step after run creation failed');
    }
  }

}
