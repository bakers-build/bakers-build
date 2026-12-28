<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Validation\Constraint;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates the BbParentBaseBranch constraint.
 */
final class ParentBaseBranchConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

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
  public function validate(mixed $ticket, Constraint $constraint): void {
    assert($constraint instanceof ParentBaseBranchConstraint);
    if (!$ticket instanceof BbTicketInterface || $ticket->get('parent_id')->isEmpty() || $ticket->get('base_branch_override')->isEmpty()) {
      return;
    }
    $field = $this->changedField($ticket);
    if ($field === NULL) {
      return;
    }
    $parent = $ticket->get('parent_id')->entity;
    $readable = $parent instanceof BbTicketInterface && $parent->access('view');
    $this->context->buildViolation($readable ? $constraint->message : $constraint->unreadableMessage)
      ->setParameters($readable ? ['@branch' => (string) $parent->get('branch_name')->value] : [])
      ->atPath($field)
      ->addViolation();
  }

  /**
   * The field that newly completes the pair, NULL when the pair is stored.
   *
   * It carries the violation, because JSON:API and forms drop violations of
   * fields they do not write.
   */
  private function changedField(BbTicketInterface $ticket): ?string {
    $stored = $ticket->isNew() ? NULL : $this->entityTypeManager->getStorage('bb_ticket')->loadUnchanged($ticket->id());
    foreach (['parent_id', 'base_branch_override'] as $field) {
      if (!$stored instanceof BbTicketInterface || !$ticket->get($field)->equals($stored->get($field))) {
        return $field;
      }
    }
    return NULL;
  }

}
