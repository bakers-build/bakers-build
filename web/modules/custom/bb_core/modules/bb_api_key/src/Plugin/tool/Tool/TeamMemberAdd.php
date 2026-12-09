<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Adds a service account to a team, or changes its rank there.
 */
#[Tool(
  id: 'bakers_team_member_add',
  label: new TranslatableMarkup('Add service account to team'),
  description: new TranslatableMarkup('Adds a service account to a team as member or reporter, or changes its rank in that team. A provisioner service account may add the accounts it created to the teams of its workspace.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  // Any workspace rank has it; ServiceAccountProvisioner::mayManage() rules.
  permission: 'view bb_workspace',
  input_definitions: [
    'team' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Team'),
      description: new TranslatableMarkup('Team UUID.'),
      constraints: ['NotBlank' => []],
    ),
    'account' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Account'),
      description: new TranslatableMarkup('Service account UUID.'),
      constraints: ['NotBlank' => []],
    ),
    'role' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Role'),
      description: new TranslatableMarkup('member or reporter.'),
      constraints: ['NotBlank' => []],
    ),
  ],
  output_definitions: [],
)]
final class TeamMemberAdd extends ServiceAccountToolBase {

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $user = $this->manageableAccount((string) $values['account']);
    $team = $this->manageableTeam((string) $values['team'], $user);
    $this->provisioner->addToTeam($team, $user, (string) $values['role'], $this->currentUser);
    return ExecutableResult::success(new TranslatableMarkup('Service account added to the team.'), []);
  }

}
