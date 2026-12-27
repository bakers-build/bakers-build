<?php

declare(strict_types=1);

namespace Drupal\bb_track\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;

/**
 * Release a fee for billing, or take the release back.
 */
#[Tool(
  id: 'bakers_billing_account_release',
  label: new TranslatableMarkup('Release a fee for billing'),
  description: new TranslatableMarkup('Releases a single or milestone fee of a billing account for billing, or takes the release back while the fee is on no draft or billed sheet. A month needs no release: it is ready once it has ended. The caller must be able to edit the project. Returns the account.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  input_definitions: [
    'account' => new InputDefinition('string', new TranslatableMarkup('Billing account'), new TranslatableMarkup('Billing account UUID.')),
    'fee' => new InputDefinition('string', new TranslatableMarkup('Fee'), new TranslatableMarkup('The fee’s key from bakers_billing_account_read: single or milestone:<uuid>.')),
    'take_back' => new InputDefinition('boolean', new TranslatableMarkup('Take back'), new TranslatableMarkup('Take the release back instead.'), required: FALSE, default_value: FALSE),
  ],
  output_definitions: [
    'account' => new MapOutputDefinition(
      label: new TranslatableMarkup('Account'),
      description: new TranslatableMarkup('The account as bakers_billing_account_read returns it.'),
    ),
  ],
)]
final class BillingAccountRelease extends ToolBase {

  use BillingAccountToolTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $account = $this->pricedAccount($values['account'], TRUE);
    $take_back = !empty($values['take_back']);
    $this->refusable(fn () => $take_back
      ? $this->fees->takeBack($account, (string) $values['fee'])
      : $this->fees->release($account, (string) $values['fee']));
    return $this->accountResult($account, $take_back ? new TranslatableMarkup('Release taken back.') : new TranslatableMarkup('Fee released.'));
  }

}
