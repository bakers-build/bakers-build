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
 * Issues another API key for a service account the caller may manage.
 */
#[Tool(
  id: 'bakers_service_account_key_issue',
  label: new TranslatableMarkup('Issue service account key'),
  description: new TranslatableMarkup('Issues a new API key for a service account you may manage; a provisioner service account may do this for the accounts it created. The secret is returned only here. To renew, issue a key, then revoke the old one with bakers_service_account_key_revoke.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  // Any workspace rank has it; ServiceAccountProvisioner::mayManage() rules.
  permission: 'view bb_workspace',
  input_definitions: [
    'account' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Account'),
      description: new TranslatableMarkup('Service account UUID.'),
      constraints: ['NotBlank' => []],
    ),
    'expires' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Expires'),
      description: new TranslatableMarkup('Key expiry, a UTC date YYYY-MM-DD from tomorrow to one year ahead; default 90 days.'),
      required: FALSE,
    ),
    'label' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Label'),
      description: new TranslatableMarkup('The key name; default the account name.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'client_id' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Client ID'),
      description: new TranslatableMarkup('The new key client ID.'),
    ),
    'secret' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Secret'),
      description: new TranslatableMarkup('The new key secret, shown only once.'),
    ),
  ],
)]
final class ServiceAccountKeyIssue extends ServiceAccountToolBase {

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $user = $this->manageableAccount((string) $values['account']);
    $issued = $this->manager->issueKey($user, $this->expiry($values), $this->currentUser, (string) ($values['label'] ?? ''));
    return ExecutableResult::success(new TranslatableMarkup('Key issued.'), [
      'client_id' => (string) $issued['consumer']->get('client_id')->value,
      'secret' => $issued['secret'],
    ]);
  }

}
