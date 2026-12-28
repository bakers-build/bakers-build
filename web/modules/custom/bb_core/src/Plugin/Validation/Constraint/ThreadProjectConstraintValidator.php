<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Validation\Constraint;

use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\bb_core\Entity\BbThread;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates that a thread's runner and ticket are of its project.
 */
final class ThreadProjectConstraintValidator extends ConstraintValidator {

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    assert($constraint instanceof ThreadProjectConstraint);
    if (!$value instanceof BbThread) {
      return;
    }
    foreach (['conductor_id' => $constraint->conductorMessage, 'ticket_id' => $constraint->ticketMessage] as $field => $message) {
      $target = $value->get($field)->entity;
      if ($target instanceof FieldableEntityInterface && (int) $target->get('project_id')->target_id !== $value->getProjectId()) {
        $this->context->buildViolation($message)->atPath($field)->addViolation();
      }
    }
  }

}
