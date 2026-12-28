<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Validation\Constraint;

use Drupal\bb_core\Entity\BbRunInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates that a run has a ticket or a thread, never both.
 */
final class RunSubjectConstraintValidator extends ConstraintValidator {

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    assert($constraint instanceof RunSubjectConstraint);
    if ($value instanceof BbRunInterface && $value->get('ticket_id')->isEmpty() === $value->get('thread_id')->isEmpty()) {
      $this->context->addViolation($constraint->message);
    }
  }

}
