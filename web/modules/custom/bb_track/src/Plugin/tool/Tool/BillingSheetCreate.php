<?php

declare(strict_types=1);

namespace Drupal\bb_track\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListInputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Create a billing sheet.
 */
#[Tool(
  id: 'bakers_billing_sheet_create',
  label: new TranslatableMarkup('Create a billing sheet'),
  description: new TranslatableMarkup('Creates a draft billing sheet from the open recorded worklogs of a billing account in an inclusive period, or from exactly the given open worklogs, and from released fees and ended months. The caller must manage billing in the account’s workspace. Returns the sheet.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  input_definitions: [
    'account' => new InputDefinition('string', new TranslatableMarkup('Billing account'), new TranslatableMarkup('Billing account UUID.')),
    'from' => new InputDefinition('string', new TranslatableMarkup('From'), new TranslatableMarkup('First day, Y-m-d.')),
    'to' => new InputDefinition('string', new TranslatableMarkup('To'), new TranslatableMarkup('Last day, Y-m-d, inclusive.')),
    'worklogs' => new ListInputDefinition(label: new TranslatableMarkup('Worklogs'), description: new TranslatableMarkup('Exactly these open worklog UUIDs instead of all open ones.'), required: FALSE, item_definition: new InputDefinition('string', new TranslatableMarkup('Worklog'), new TranslatableMarkup('Worklog UUID.'))),
    'fees' => new ListInputDefinition(label: new TranslatableMarkup('Fees'), description: new TranslatableMarkup('Keys of fees ready to bill, from bakers_billing_account_read; give no worklogs ([]) for a sheet of fees only.'), required: FALSE, item_definition: new InputDefinition('string', new TranslatableMarkup('Fee'), new TranslatableMarkup('Fee key.'))),
    'note' => new InputDefinition('string', new TranslatableMarkup('Note'), new TranslatableMarkup('Optional note.'), required: FALSE),
  ],
  output_definitions: [
    'sheet' => new MapOutputDefinition(
      label: new TranslatableMarkup('Billing sheet'),
      description: new TranslatableMarkup('The sheet as bakers_billing_sheet_read returns it.'),
      property_definitions: [
        'uuid' => new OutputDefinition('string', new TranslatableMarkup('UUID'), new TranslatableMarkup('Sheet UUID.')),
        'number' => new OutputDefinition('string', new TranslatableMarkup('Number'), new TranslatableMarkup('BS-YYYY-NNNN.')),
        'state' => new OutputDefinition('string', new TranslatableMarkup('State'), new TranslatableMarkup('draft, billed or voided.')),
        'external_reference' => new OutputDefinition('string', new TranslatableMarkup('External reference'), new TranslatableMarkup('Set when billed.'), nullable: TRUE),
        'billing_type' => new OutputDefinition('string', new TranslatableMarkup('Billing type'), new TranslatableMarkup('time_material, fixed_fee or non_billable.')),
        'period_from' => new OutputDefinition('string', new TranslatableMarkup('From'), new TranslatableMarkup('First day, Y-m-d.')),
        'period_to' => new OutputDefinition('string', new TranslatableMarkup('To'), new TranslatableMarkup('Last day, Y-m-d.')),
        'note' => new OutputDefinition('string', new TranslatableMarkup('Note'), new TranslatableMarkup('The note.'), nullable: TRUE),
        'created' => new OutputDefinition('integer', new TranslatableMarkup('Created'), new TranslatableMarkup('Unix timestamp.')),
        'billed' => new OutputDefinition('integer', new TranslatableMarkup('Billed'), new TranslatableMarkup('Unix timestamp, or null.'), nullable: TRUE),
        'account' => new MapOutputDefinition(new TranslatableMarkup('Account'), new TranslatableMarkup('uuid, name, external_id.')),
        'project' => new MapOutputDefinition(new TranslatableMarkup('Project'), new TranslatableMarkup('uuid and name, or null.'), nullable: TRUE),
        'totals' => new MapOutputDefinition(new TranslatableMarkup('Totals'), new TranslatableMarkup('seconds, people, tickets, rate and amount in cents, billing_type.')),
        'budget' => new MapOutputDefinition(new TranslatableMarkup('Budget'), new TranslatableMarkup('type, total, before, this, remaining; or null.'), nullable: TRUE),
        'fees' => new ListOutputDefinition(label: new TranslatableMarkup('Fees'), description: new TranslatableMarkup('Per fee: key, label, amount in cents.')),
        'persons' => new ListOutputDefinition(label: new TranslatableMarkup('People'), description: new TranslatableMarkup('Per person: uid, name, seconds, amount, rows.')),
        'tickets' => new ListOutputDefinition(label: new TranslatableMarkup('Tickets'), description: new TranslatableMarkup('Per ticket: identifier, title, seconds.')),
      ],
    ),
  ],
)]
final class BillingSheetCreate extends ToolBase {

  use BillingSheetToolTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $account = $this->managedAccount($values['account']);
    $sheet = $this->refusable(fn() => $this->sheets->create($account, (string) $values['from'], (string) $values['to'], $values['worklogs'] ?? NULL, $values['note'] ?? NULL, $values['fees'] ?? []));
    return $this->sheetResult($sheet, new TranslatableMarkup('Billing sheet created.'));
  }

}
