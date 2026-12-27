<?php

declare(strict_types=1);

namespace Drupal\bb_track\Plugin\tool\Tool;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Plugin\tool\Tool\PagedQueryTrait;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Entity\Worklog;
use Drupal\bb_track\Statistics\BillingReport;
use Drupal\bb_track\WorkTimeRules;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\user\UserInterface;

/**
 * Lists the recorded time of a billing account across people.
 */
#[Tool(
  id: 'bakers_worklog_billing_list',
  label: new TranslatableMarkup('List billable worklogs'),
  description: new TranslatableMarkup('Lists the recorded and approved, non-voided worklogs of a billing account between two civil dates across people, oldest first, by billing status: open (on no sheet), draft (on a draft sheet), billed (on a billed sheet) or all. The caller must manage billing in the account’s workspace.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'account' => new InputDefinition('string', new TranslatableMarkup('Billing account'), new TranslatableMarkup('Billing account UUID.')),
    'from' => new InputDefinition('string', new TranslatableMarkup('From'), new TranslatableMarkup('First day, Y-m-d.')),
    'to' => new InputDefinition('string', new TranslatableMarkup('To'), new TranslatableMarkup('Last day, Y-m-d, inclusive.')),
    'status' => new InputDefinition('string', new TranslatableMarkup('Status'), new TranslatableMarkup('open, draft, billed or all; default open.'), required: FALSE),
    'limit' => new InputDefinition('integer', new TranslatableMarkup('Limit'), new TranslatableMarkup('Rows per page, 1-100; default 50.'), required: FALSE),
    'offset' => new InputDefinition('integer', new TranslatableMarkup('Offset'), new TranslatableMarkup('Rows to skip; default 0.'), required: FALSE),
  ],
  output_definitions: [
    'worklogs' => new ListOutputDefinition(
      label: new TranslatableMarkup('Worklogs'),
      description: new TranslatableMarkup('The page, by date.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Worklog'),
        description: new TranslatableMarkup('One worklog.'),
        property_definitions: [
          'id' => new OutputDefinition('string', new TranslatableMarkup('UUID'), new TranslatableMarkup('Worklog UUID.')),
          'person' => new MapOutputDefinition(new TranslatableMarkup('Person'), new TranslatableMarkup('uid and name.')),
          'date' => new OutputDefinition('string', new TranslatableMarkup('Date'), new TranslatableMarkup('Civil date, Y-m-d.')),
          'ticket' => new MapOutputDefinition(new TranslatableMarkup('Ticket'), new TranslatableMarkup('identifier and title, or null.'), nullable: TRUE),
          'description' => new OutputDefinition('string', new TranslatableMarkup('Description'), new TranslatableMarkup('What was done.'), nullable: TRUE),
          'seconds' => new OutputDefinition('integer', new TranslatableMarkup('Seconds'), new TranslatableMarkup('Duration.')),
          'sheet' => new OutputDefinition('string', new TranslatableMarkup('Sheet'), new TranslatableMarkup('Billing sheet number, or null when open.'), nullable: TRUE),
          'state' => new OutputDefinition('string', new TranslatableMarkup('State'), new TranslatableMarkup('recorded or approved.')),
          'billing_status' => new OutputDefinition('string', new TranslatableMarkup('Billing status'), new TranslatableMarkup('open, non_billable, draft or billed.')),
        ],
      ),
    ),
    'next_offset' => new OutputDefinition('integer', new TranslatableMarkup('Next offset'), new TranslatableMarkup('Offset of the next page, or null on the last page.'), nullable: TRUE),
  ],
)]
final class WorklogBillingList extends ToolBase {

  use BillingSheetToolTrait;
  use PagedQueryTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $account = $this->managedAccount($values['account']);
    $status = $values['status'] ?? 'open';
    if (!in_array($status, ['open', 'draft', 'billed', 'all'], TRUE)) {
      throw new \InvalidArgumentException('Status is open, draft, billed or all.');
    }
    $from = WorkTimeRules::date($values['from']);
    $to = WorkTimeRules::date($values['to']);
    if ($to < $from) {
      throw new \InvalidArgumentException('From must not be after to.');
    }
    $storage = $this->entities->getStorage('bb_track_worklog');
    // Access is the manage check above; the worklog query access is per owner.
    $query = $storage->getQuery()->accessCheck(FALSE)
      ->condition('account_id', $account->id())
      ->condition('state', BillingReport::STATES, 'IN')
      ->condition('voided', 0)
      ->condition('work_date', [$from, $to], 'BETWEEN')
      ->sort('work_date')->sort('id');
    if ($status !== 'all') {
      $query->condition('billing_status', $status);
    }
    [$ids, $next] = $this->page($query, $values);
    $rows = [];
    foreach ($storage->loadMultiple($ids) as $entry) {
      assert($entry instanceof Worklog);
      $owner = $entry->get('owner_user_id')->entity;
      $ticket = $entry->get('ticket_id')->entity;
      $sheet = $entry->get('billing_sheet_id')->entity;
      $rows[] = [
        'id' => $entry->uuid(),
        'person' => [
          'uid' => (int) $entry->get('owner_user_id')->target_id,
          'name' => $owner instanceof UserInterface ? $owner->getDisplayName() : NULL,
        ],
        'date' => $entry->get('work_date')->value,
        'ticket' => $ticket instanceof ContentEntityInterface ? [
          'identifier' => $ticket->get('identifier')->value,
          'title' => $ticket->label(),
        ] : NULL,
        'description' => $entry->get('description')->value,
        'seconds' => (int) $entry->get('duration_seconds')->value,
        'sheet' => $sheet instanceof BillingSheet ? $sheet->get('number')->value : NULL,
        'state' => $entry->get('state')->value,
        'billing_status' => $entry->get('billing_status')->value,
      ];
    }
    $message = new TranslatableMarkup('@count worklogs.', ['@count' => count($rows)]);
    return ExecutableResult::success($message, [
      'worklogs' => $rows,
      'next_offset' => $next,
    ]);
  }

}
