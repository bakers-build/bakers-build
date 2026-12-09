<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Creates a service account in a team the caller may manage, with its key.
 */
#[Tool(
  id: 'bakers_service_account_create',
  label: new TranslatableMarkup('Create service account'),
  description: new TranslatableMarkup("Creates a service account (bot) in a team's workspace, makes it a member of that team and issues its first API key. A provisioner service account may do this in the teams of its workspace. The secret is returned only here."),
  operation: ToolOperation::Write,
  destructive: FALSE,
  // Any workspace rank has it; ServiceAccountProvisioner::mayManage() rules.
  permission: 'view bb_workspace',
  input_definitions: [
    'team' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Team'),
      description: new TranslatableMarkup('Team UUID; the account joins it and its workspace.'),
      constraints: ['NotBlank' => []],
    ),
    'name' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Name'),
      description: new TranslatableMarkup('A name; the account name becomes service-<name>-<8 hex>.'),
      constraints: ['NotBlank' => []],
    ),
    'workspace_role' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Workspace role'),
      description: new TranslatableMarkup('guest or contributor.'),
      constraints: ['NotBlank' => []],
    ),
    'team_role' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Team role'),
      description: new TranslatableMarkup('member or reporter.'),
      constraints: ['NotBlank' => []],
    ),
    'expires' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Expires'),
      description: new TranslatableMarkup('Key expiry, a UTC date YYYY-MM-DD from tomorrow to one year ahead; default 90 days.'),
      required: FALSE,
    ),
    'key_label' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Key label'),
      description: new TranslatableMarkup('The key name; default the account name.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'uuid' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('UUID'),
      description: new TranslatableMarkup('The service account UUID.'),
    ),
    'name' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Name'),
      description: new TranslatableMarkup('The generated account name.'),
    ),
    'client_id' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Client ID'),
      description: new TranslatableMarkup('The API key client ID.'),
    ),
    'secret' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Secret'),
      description: new TranslatableMarkup('The API key secret, shown only once.'),
    ),
  ],
)]
final class ServiceAccountCreate extends ServiceAccountToolBase {

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $team = $this->manageableTeam((string) $values['team']);
    $issued = $this->manager->create(
      $this->workspaceOf($team),
      $team,
      (string) $values['name'],
      (string) $values['workspace_role'],
      (string) $values['team_role'],
      $this->expiry($values),
      $this->currentUser,
      (string) ($values['key_label'] ?? ''),
    );
    return ExecutableResult::success(new TranslatableMarkup('Service account created.'), [
      'uuid' => (string) $issued['user']->uuid(),
      'name' => $issued['user']->getAccountName(),
      'client_id' => (string) $issued['consumer']->get('client_id')->value,
      'secret' => $issued['secret'],
    ]);
  }

}
