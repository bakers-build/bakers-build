<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Keeps a thread's runner and ticket in the thread's project.
 */
#[Constraint(
  id: 'BbThreadProject',
  label: new TranslatableMarkup('bakers.build thread project'),
  type: ['entity:bb_thread'],
)]
final class ThreadProjectConstraint extends SymfonyConstraint {

  /**
   * Violation when the runner serves another project.
   *
   * @var string
   */
  public string $conductorMessage = 'The runner belongs to a different project.';

  /**
   * Violation when the ticket is in another project.
   *
   * @var string
   */
  public string $ticketMessage = 'The ticket belongs to a different project.';

}
