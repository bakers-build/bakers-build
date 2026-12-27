<?php

declare(strict_types=1);

namespace Drupal\bb_track\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_track\AccountValidation;
use Drupal\bb_track\Entity\Account;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListInputDefinition;
use Drupal\tool\TypedData\MapInputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;

/**
 * Change the billing terms and fees of a billing account.
 */
#[Tool(
  id: 'bakers_billing_account_update',
  label: new TranslatableMarkup('Update a billing account'),
  description: new TranslatableMarkup('Changes the billing terms and fees of a billing account; terms not given are kept, or cleared when the new type or kind of fee cannot carry them, and an empty text clears one. A released fee or one on a billing sheet cannot be changed. The caller must be able to edit the project. Returns the account.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  input_definitions: [
    'account' => new InputDefinition('string', new TranslatableMarkup('Billing account'), new TranslatableMarkup('Billing account UUID.')),
    'billing_type' => new InputDefinition('string', new TranslatableMarkup('Billing type'), new TranslatableMarkup('time_material, fixed_fee or non_billable.'), required: FALSE),
    'fee_kind' => new InputDefinition('string', new TranslatableMarkup('Kind of fee'), new TranslatableMarkup('For a fixed fee: single, milestones or monthly.'), required: FALSE),
    'fixed_fee' => new InputDefinition('string', new TranslatableMarkup('Fee'), new TranslatableMarkup('The single or the monthly fee, e.g. 1500.00.'), required: FALSE),
    'fee_planned' => new InputDefinition('string', new TranslatableMarkup('Planned day'), new TranslatableMarkup('Planned day of a single fee, Y-m-d; it releases nothing.'), required: FALSE),
    'month_first' => new InputDefinition('string', new TranslatableMarkup('First month'), new TranslatableMarkup('First month of a monthly fee, YYYY-MM.'), required: FALSE),
    'month_last' => new InputDefinition('string', new TranslatableMarkup('Last month'), new TranslatableMarkup('Last month of a monthly fee, YYYY-MM; empty leaves it open.'), required: FALSE),
    'hourly_rate' => new InputDefinition('string', new TranslatableMarkup('Hourly rate'), new TranslatableMarkup('Rate per hour, e.g. 90.00. With a fixed fee it only measures the fee’s use.'), required: FALSE),
    'budget_kind' => new InputDefinition('string', new TranslatableMarkup('Budget kind'), new TranslatableMarkup('none, hours or amount; a fixed fee is its own budget.'), required: FALSE),
    'budget_value' => new InputDefinition('string', new TranslatableMarkup('Budget'), new TranslatableMarkup('Hours or amount.'), required: FALSE),
    'budget_resets_monthly' => new InputDefinition('boolean', new TranslatableMarkup('Budget resets monthly'), new TranslatableMarkup('Whether the budget starts anew each month.'), required: FALSE),
    'milestone_fees' => new ListInputDefinition(
      label: new TranslatableMarkup('Milestone fees'),
      description: new TranslatableMarkup('The complete list in its order; it replaces the stored one.'),
      required: FALSE,
      item_definition: new MapInputDefinition(
        label: new TranslatableMarkup('Milestone fee'),
        description: new TranslatableMarkup('One milestone and its fee.'),
        property_definitions: [
          'milestone' => new InputDefinition('string', new TranslatableMarkup('Milestone'), new TranslatableMarkup('Milestone name or UUID of the project.')),
          'fee' => new InputDefinition('string', new TranslatableMarkup('Fee'), new TranslatableMarkup('The fee, e.g. 500.00.')),
        ],
      ),
    ),
  ],
  output_definitions: [
    'account' => new MapOutputDefinition(
      label: new TranslatableMarkup('Account'),
      description: new TranslatableMarkup('The account as bakers_billing_account_read returns it.'),
    ),
  ],
)]
final class BillingAccountUpdate extends ToolBase {

  use BillingAccountToolTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $account = $this->pricedAccount($values['account'], TRUE);
    $given = array_filter($values, static fn (mixed $value): bool => $value !== NULL);
    $terms = array_map(
      static fn (mixed $value): mixed => $value === '' ? NULL : $value,
      array_intersect_key($given, array_flip(AccountValidation::TERMS)),
    );
    $fees = isset($given['milestone_fees']) ? $this->milestoneFees($account, $given['milestone_fees']) : NULL;
    if ($terms === [] && $fees === NULL) {
      throw new \InvalidArgumentException('Nothing to change: give a term or milestone fees.');
    }
    $account = $this->refusable(fn (): Account => $this->fees->saveFees($account, $terms, $fees));
    return $this->accountResult($account, new TranslatableMarkup('Billing account updated.'));
  }

  /**
   * The given list with its milestones resolved in the account's project.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account.
   * @param list<array{milestone: string, fee: string}> $list
   *   The input.
   *
   * @return list<array{milestone: \Drupal\bb_core\Entity\BbMilestone, fee: string}>
   *   The list for AccountFees.
   */
  private function milestoneFees(Account $account, array $list): array {
    $project = $account->get('project_id')->entity;
    assert($project instanceof BbProjectInterface);
    return array_map(fn (array $row): array => [
      'milestone' => $this->readableMilestone($project, (string) $row['milestone']),
      'fee' => (string) $row['fee'],
    ], array_values($list));
  }

}
