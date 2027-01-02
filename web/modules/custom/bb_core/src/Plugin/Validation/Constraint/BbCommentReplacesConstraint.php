<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Which comment a newer one may replace.
 */
#[Constraint(
  id: 'BbCommentReplaces',
  label: new TranslatableMarkup('bakers.build replaced comment', [], ['context' => 'Validation']),
)]
final class BbCommentReplacesConstraint extends SymfonyConstraint {

  /**
   * The replaced comment belongs to another ticket.
   */
  public string $otherTicket = 'The replaced comment belongs to another ticket.';

  /**
   * The replaced comment has another type.
   */
  public string $otherType = 'The replaced comment has the type %type; a comment replaces only one of its own type.';

  /**
   * One of the two comments is a human review.
   */
  public string $review = 'A human review neither replaces a comment nor is replaced.';

  /**
   * The comment has a successor the caller may see.
   */
  public string $alreadyReplaced = 'The comment is already replaced by @successor.';

  /**
   * The comment has a successor the caller may not see.
   */
  public string $alreadyReplacedHidden = 'The comment is already replaced.';

}
