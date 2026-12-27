<?php

declare(strict_types=1);

namespace Drupal\bb_track\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Bill a billing sheet.
 */
#[Tool(
  id: 'bakers_billing_sheet_bill',
  label: new TranslatableMarkup('Bill a billing sheet'),
  description: new TranslatableMarkup('Marks a draft billing sheet billed with the external reference of the invoice made elsewhere, snapshots it and locks its worklogs. Returns the sheet.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  input_definitions: [
    'sheet' => new InputDefinition('string', new TranslatableMarkup('Billing sheet'), new TranslatableMarkup('Billing sheet UUID.')),
    'external_reference' => new InputDefinition('string', new TranslatableMarkup('External reference'), new TranslatableMarkup('The invoice reference, 1 to 255 characters.')),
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
final class BillingSheetBill extends ToolBase {

  use BillingSheetToolTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $sheet = $this->managedSheet($values['sheet']);
    $sheet = $this->refusable(fn() => $this->sheets->bill($sheet, (string) $values['external_reference']));
    return $this->sheetResult($sheet, new TranslatableMarkup('Billing sheet billed.'));
  }

}
