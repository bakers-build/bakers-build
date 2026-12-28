<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * A ticket has a parent or a base branch of its own, not both.
 *
 * Applies on every write path (Web, JSON:API, tools). A stored pair is not
 * checked again, so existing tickets stay valid.
 */
#[Constraint(
  id: 'BbParentBaseBranch',
  label: new TranslatableMarkup('bakers.build ticket with a parent has no base branch of its own'),
  type: ['entity:bb_ticket'],
)]
final class ParentBaseBranchConstraint extends SymfonyConstraint {

  /**
   * Violation message.
   *
   * @var string
   */
  public string $message = "A ticket with a parent is based on the parent's branch, @branch, and cannot have its own. Leave base_branch empty.";

  /**
   * Violation when the writer cannot read the parent, whose branch is private.
   *
   * @var string
   */
  public string $unreadableMessage = "A ticket with a parent is based on the parent's branch and cannot have its own. Leave base_branch empty.";

}
