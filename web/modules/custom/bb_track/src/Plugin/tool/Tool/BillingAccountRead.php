<?php

declare(strict_types=1);

namespace Drupal\bb_track\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_track\Entity\Account;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;

/**
 * Read billing accounts with their figures.
 */
#[Tool(
  id: 'bakers_billing_account_read',
  label: new TranslatableMarkup('Read billing accounts'),
  description: new TranslatableMarkup('Returns one billing account, or all of a project, with budget, recorded, remaining and ready to bill in total and per fee. The caller must be able to edit the project or manage billing in its workspace.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'account' => new InputDefinition('string', new TranslatableMarkup('Billing account'), new TranslatableMarkup('Billing account UUID; give this or a project.'), required: FALSE),
    'project' => new InputDefinition('string', new TranslatableMarkup('Project'), new TranslatableMarkup('Project key or UUID, for all its billing accounts.'), required: FALSE),
  ],
  output_definitions: [
    'accounts' => new ListOutputDefinition(
      label: new TranslatableMarkup('Accounts'),
      description: new TranslatableMarkup('The billing accounts by name, archived ones included.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Account'),
        description: new TranslatableMarkup('uuid, name, external_id, active, project; the stored terms billing_type, fee_kind, fixed_fee, fee_planned, month_first, month_last, hourly_rate, budget_kind, budget_value, budget_resets_monthly; unit (hours, amount or null) and rate; total; and fees. Total and each fee have budget, recorded_seconds, recorded_amount, remaining, ready_seconds and ready_amount, money in cents, time in seconds, null when unknown for lack of a rate. A fee also has key, label, amount, planned, released, released_by, due and sheet.'),
      ),
    ),
  ],
)]
final class BillingAccountRead extends ToolBase {

  use BillingAccountToolTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    if (empty($values['account']) === empty($values['project'])) {
      throw new \InvalidArgumentException('Give an account or a project.');
    }
    $accounts = empty($values['project'])
      ? [$this->pricedAccount($values['account'], FALSE)]
      : $this->projectAccounts($this->pricedProject($values['project']));
    return ExecutableResult::success(
      new TranslatableMarkup('@count billing accounts.', ['@count' => count($accounts)]),
      ['accounts' => array_map($this->accountOutput(...), $accounts)],
    );
  }

  /**
   * The project, if the caller may see its prices.
   *
   * @throws \InvalidArgumentException
   *   "Billing account not found." for an unknown or closed project alike.
   */
  private function pricedProject(string $project): BbProjectInterface {
    try {
      $found = $this->readableProject($project);
    }
    catch (\InvalidArgumentException) {
      $found = NULL;
    }
    if ($found === NULL || !$this->seesPrices($found, FALSE)) {
      throw new \InvalidArgumentException('Billing account not found.');
    }
    return $found;
  }

  /**
   * The project's billing accounts by name.
   *
   * @return list<\Drupal\bb_track\Entity\Account>
   *   The accounts.
   */
  private function projectAccounts(BbProjectInterface $project): array {
    $storage = $this->entities->getStorage('bb_track_account');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('project_id', $project->id())->sort('name')->sort('id')->execute();
    return array_values(array_filter($storage->loadMultiple($ids), static fn ($account): bool => $account instanceof Account));
  }

}
