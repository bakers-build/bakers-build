<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Deletes a service account of a workspace the caller administers.
 */
#[Tool(
  id: 'bakers_service_account_delete',
  label: new TranslatableMarkup('Delete service account'),
  description: new TranslatableMarkup('Deletes a service account for good; only an administrator of its workspace may, not a provisioner. Revokes its keys and tokens, removes it as assignee, reviewer and runner from open tickets, stops its ticket triggers and deletes its machines, or disables those with run or ticket history. What it wrote stays and shows "Unknown user" as author, which cannot be undone; teams, groups and projects it owns stay, but only the site administrator can open its private projects afterwards. A shared private network it syncs needs another sync account. Refused while a runner of its machines is online or has an active run.'),
  operation: ToolOperation::Write,
  destructive: TRUE,
  // Any workspace rank has it; ServiceAccountManager::delete() rules.
  permission: 'view bb_workspace',
  input_definitions: [
    'account' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Account'),
      description: new TranslatableMarkup('Service account UUID.'),
      constraints: ['NotBlank' => []],
    ),
  ],
  output_definitions: [],
)]
final class ServiceAccountDelete extends ServiceAccountToolBase {

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $this->manager->delete($this->manageableAccount((string) $values['account']), $this->currentUser);
    return ExecutableResult::success(new TranslatableMarkup('Service account deleted.'), []);
  }

}
