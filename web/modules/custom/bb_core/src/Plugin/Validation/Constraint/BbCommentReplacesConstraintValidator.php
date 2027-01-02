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
 * The field's own reference check already refuses a new reference to a comment
 * the caller may not view.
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
    // An edit must not break the mark from the replaced side either, whoever
    // may see the successor.
    if (!$value->isNew()) {
      foreach ($this->successors($value) as $successor) {
        $this->validatePair($successor, $value, $constraint);
      }
    }
    $replaced = $value->get('replaces')->entity;
    if (!$replaced instanceof BbCommentInterface || ($value->isNew() && !$replaced->access('view'))) {
      return;
    }
    if ($this->validatePair($value, $replaced, $constraint)) {
      $this->refuseSecondSuccessor($value, $replaced, $constraint);
    }
  }

  /**
   * Whether one comment may replace the other; adds the violation if not.
   */
  private function validatePair(BbCommentInterface $comment, BbCommentInterface $replaced, BbCommentReplacesConstraint $constraint): bool {
    if ($comment->bundle() === 'review' || $replaced->bundle() === 'review') {
      $this->context->addViolation($constraint->review);
      return FALSE;
    }
    if ($replaced->getTicketId() !== $comment->getTicketId()) {
      $this->context->addViolation($constraint->otherTicket);
      return FALSE;
    }
    if ($replaced->get('type')->value !== $comment->get('type')->value) {
      $this->context->addViolation($constraint->otherType, ['%type' => $replaced->get('type')->value]);
      return FALSE;
    }
    return TRUE;
  }

  /**
   * The stored comments that replace this one, whoever may see them.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbCommentInterface>
   *   At most one comment, keyed by id.
   */
  private function successors(BbCommentInterface $replaced): array {
    /** @var array<int|string, \Drupal\bb_core\Entity\BbCommentInterface> $successors */
    $successors = $this->entityTypeManager->getStorage('bb_comment')->loadByProperties(['replaces' => $replaced->id()]);
    return $successors;
  }

  /**
   * Refuses a comment that another one replaced before.
   */
  private function refuseSecondSuccessor(BbCommentInterface $comment, BbCommentInterface $replaced, BbCommentReplacesConstraint $constraint): void {
    $successors = $this->successors($replaced);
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
