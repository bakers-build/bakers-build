<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Validation\Constraint;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_core\Entity\BbCommentInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates BbCommentReplacesConstraint.
 *
 * The field's own reference check already refuses a comment the caller may not
 * view.
 */
final class BbCommentReplacesConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('entity_type.manager'));
  }

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    assert($constraint instanceof BbCommentReplacesConstraint);
    if (!$value instanceof BbCommentInterface) {
      return;
    }
    $replaced = $value->get('replaces')->entity;
    if (!$replaced instanceof BbCommentInterface || !$replaced->access('view')) {
      return;
    }
    if ($value->bundle() === 'review' || $replaced->bundle() === 'review') {
      $this->context->addViolation($constraint->review);
      return;
    }
    if ($replaced->getTicketId() !== $value->getTicketId()) {
      $this->context->addViolation($constraint->otherTicket);
      return;
    }
    if ($replaced->get('type')->value !== $value->get('type')->value) {
      $this->context->addViolation($constraint->otherType, ['%type' => $replaced->get('type')->value]);
      return;
    }
    $this->refuseSecondSuccessor($value, $replaced, $constraint);
  }

  /**
   * Refuses a comment that another one replaced before.
   */
  private function refuseSecondSuccessor(BbCommentInterface $comment, BbCommentInterface $replaced, BbCommentReplacesConstraint $constraint): void {
    $successors = $this->entityTypeManager->getStorage('bb_comment')->loadByProperties(['replaces' => $replaced->id()]);
    unset($successors[$comment->id() ?? 0]);
    $successor = reset($successors);
    if ($successor === FALSE) {
      return;
    }
    if ($successor->access('view')) {
      $this->context->addViolation($constraint->alreadyReplaced, ['@successor' => $successor->uuid()]);
      return;
    }
    $this->context->addViolation($constraint->alreadyReplacedHidden);
  }

}
