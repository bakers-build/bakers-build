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
 * Update a billing sheet.
 */
#[Tool(
  id: 'bakers_billing_sheet_update',
  label: new TranslatableMarkup('Update a billing sheet'),
  description: new TranslatableMarkup('Changes a draft billing sheet: adds open worklogs of its period and fees ready to bill of its account, removes its own, sets the note. Returns the sheet.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  input_definitions: [
    'sheet' => new InputDefinition('string', new TranslatableMarkup('Billing sheet'), new TranslatableMarkup('Billing sheet UUID.')),
    'add' => new ListInputDefinition(label: new TranslatableMarkup('Add'), description: new TranslatableMarkup('UUIDs of open worklogs of the account and period to add.'), required: FALSE, item_definition: new InputDefinition('string', new TranslatableMarkup('Worklog'), new TranslatableMarkup('Worklog UUID.'))),
    'remove' => new ListInputDefinition(label: new TranslatableMarkup('Remove'), description: new TranslatableMarkup('UUIDs of worklogs on the sheet to remove.'), required: FALSE, item_definition: new InputDefinition('string', new TranslatableMarkup('Worklog'), new TranslatableMarkup('Worklog UUID.'))),
    'add_fees' => new ListInputDefinition(label: new TranslatableMarkup('Add fees'), description: new TranslatableMarkup('Keys of the account’s fees ready to bill.'), required: FALSE, item_definition: new InputDefinition('string', new TranslatableMarkup('Fee'), new TranslatableMarkup('Fee key.'))),
    'remove_fees' => new ListInputDefinition(label: new TranslatableMarkup('Remove fees'), description: new TranslatableMarkup('Keys of fees on the sheet to remove.'), required: FALSE, item_definition: new InputDefinition('string', new TranslatableMarkup('Fee'), new TranslatableMarkup('Fee key.'))),
    'note' => new InputDefinition('string', new TranslatableMarkup('Note'), new TranslatableMarkup('The new note; omit to keep it.'), required: FALSE),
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
final class BillingSheetUpdate extends ToolBase {

  use BillingSheetToolTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $sheet = $this->managedSheet($values['sheet']);
    $sheet = $this->refusable(fn() => $this->sheets->update($sheet, $values['add'] ?? [], $values['remove'] ?? [], $values['note'] ?? NULL, $values['add_fees'] ?? [], $values['remove_fees'] ?? []));
    return $this->sheetResult($sheet, new TranslatableMarkup('Billing sheet updated.'));
  }

}
