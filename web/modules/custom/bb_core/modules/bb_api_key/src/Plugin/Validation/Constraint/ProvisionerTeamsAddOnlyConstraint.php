<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * A provisioner keeps every team of a saved project.
 *
 * Applied to `bb_project.teams`. A provisioner edits that field only to add a
 * team it owns or adopted; a project editor is untouched.
 */
#[Constraint(
  id: 'BbProvisionerTeamsAddOnly',
  label: new TranslatableMarkup('Provisioner adds project teams only'),
)]
final class ProvisionerTeamsAddOnlyConstraint extends SymfonyConstraint {

  /**
   * Violation message when a provisioner drops a team.
   *
   * @var string
   */
  public string $message = 'A provisioner only adds teams to a project.';

}
