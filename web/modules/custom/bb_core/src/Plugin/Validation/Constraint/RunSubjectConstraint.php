<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Keeps a run on exactly one ticket or thread.
 */
#[Constraint(
  id: 'BbRunSubject',
  label: new TranslatableMarkup('bakers.build run subject'),
  type: ['entity:bb_run'],
)]
final class RunSubjectConstraint extends SymfonyConstraint {

  /**
   * Violation when both or neither are set.
   *
   * @var string
   */
  public string $message = 'A run belongs to exactly one ticket or thread.';

}
