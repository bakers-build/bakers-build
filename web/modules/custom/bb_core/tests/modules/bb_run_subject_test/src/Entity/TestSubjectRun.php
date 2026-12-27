<?php

declare(strict_types=1);

namespace Drupal\bb_run_subject_test\Entity;

use Drupal\bb_core\Entity\BbRun;
use Drupal\bb_core\Entity\RunSubjectInterface;

/**
 * A run that works on a test subject.
 */
final class TestSubjectRun extends BbRun {

  /**
   * {@inheritdoc}
   */
  public function getSubject(): ?RunSubjectInterface {
    $subject = $this->get('test_subject_id')->entity;
    return $subject instanceof RunSubjectInterface ? $subject : parent::getSubject();
  }

}
