<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Revokes one API key of a service account the caller may manage.
 */
#[Tool(
  id: 'bakers_service_account_key_revoke',
  label: new TranslatableMarkup('Revoke service account key'),
  description: new TranslatableMarkup('Revokes one API key of a service account you may manage; its tokens stop working at once. A provisioner service account may do this for the accounts it created.'),
  operation: ToolOperation::Write,
  destructive: TRUE,
  // Any workspace rank has it; ServiceAccountProvisioner::mayManage() rules.
  permission: 'view bb_workspace',
  input_definitions: [
    'account' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Account'),
      description: new TranslatableMarkup('Service account UUID.'),
      constraints: ['NotBlank' => []],
    ),
    'key' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Key'),
      description: new TranslatableMarkup('The client ID of the key to revoke.'),
      constraints: ['NotBlank' => []],
    ),
  ],
  output_definitions: [],
)]
final class ServiceAccountKeyRevoke extends ServiceAccountToolBase {

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $user = $this->manageableAccount((string) $values['account']);
    $this->manager->revokeKey($user, $this->keyOf($user, (string) $values['key']), $this->currentUser);
    return ExecutableResult::success(new TranslatableMarkup('Key revoked.'), []);
  }

}
