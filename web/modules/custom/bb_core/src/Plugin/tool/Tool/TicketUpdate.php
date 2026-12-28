<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListInputDefinition;
use Drupal\tool\TypedData\MapInputDefinition;

/**
 * Changes a ticket's fields, labels and freeze in one save.
 */
#[Tool(
  id: 'bakers_ticket_update',
  label: new TranslatableMarkup('Update a ticket'),
  description: new TranslatableMarkup('Changes an open ticket’s title, description (Markdown, replaced whole), conductor, assignee (a user UUID, empty to clear), labels (added or removed by name, every other one kept), frozen flag, priority (1 High, 2 Medium, 3 Low, 0 to clear; any other value saves nothing), time estimate (seconds, 0 to clear; a negative value saves nothing), origin (the source issue’s absolute http or https URL, empty to clear; any other value saves nothing), reviewers (added or removed by user UUID), links (upserted by exact URI or removed), environments and referenced tickets (added or removed, every other one kept), blockers (added or removed by ticket identifier or UUID; an added blocker must be a readable, open ticket of the same project that creates no cycle, else nothing is saved), base branch (a git branch name, empty to clear) and parent (a readable ticket of the same project that creates no cycle, empty to clear); fields left out keep their values. The base branch is the stored base branch, else the parent’s branch, else the project’s default branch, else main; base branch and parent are refused while a run is active (running, or claimed within its lease), in review, or when the ticket is closed. A closed ticket accepts only time estimate and origin; any other input refuses the whole call. Setting a conductor dispatches a run on the ticket’s current state and fills an empty assignee with the conductor’s owner, also after the assignee is cleared; changing the assignee keeps the conductor. Returns the saved values.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  permission: 'view bb_ticket',
  input_definitions: [
    'ticket' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Ticket'),
      description: new TranslatableMarkup('Ticket identifier (e.g. BAKERS-15) or UUID.'),
      constraints: ['NotBlank' => []],
    ),
    'title' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Title'),
      description: new TranslatableMarkup('The new title, stored verbatim.'),
      required: FALSE,
    ),
    'description' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Description'),
      description: new TranslatableMarkup('The new description as Markdown source; replaces the whole text, empty clears it. Raw HTML is stripped.'),
      required: FALSE,
    ),
    'conductor' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Conductor'),
      description: new TranslatableMarkup('UUID of an active conductor of the ticket’s project.'),
      required: FALSE,
    ),
    'assignee' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Assignee'),
      description: new TranslatableMarkup('UUID of the user to assign, when they may be assigned in the ticket’s workspace; empty clears the assignee. The conductor is kept.'),
      required: FALSE,
    ),
    'labels_add' => new ListInputDefinition(
      label: new TranslatableMarkup('Labels to add'),
      description: new TranslatableMarkup('Label names to add, e.g. agent:claude; created in the ticket’s workspace when missing and allowed. Existing labels are kept.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Label'),
        description: new TranslatableMarkup('One label name.'),
        constraints: ['NotBlank' => []],
      ),
    ),
    'labels_remove' => new ListInputDefinition(
      label: new TranslatableMarkup('Labels to remove'),
      description: new TranslatableMarkup('Label names to remove; names the ticket does not carry are ignored. Every other label is kept.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Label'),
        description: new TranslatableMarkup('One label name.'),
        constraints: ['NotBlank' => []],
      ),
    ),
    'frozen' => new InputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Frozen'),
      description: new TranslatableMarkup('TRUE freezes the ticket for a release batch, FALSE unfreezes it.'),
      required: FALSE,
    ),
    'priority' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Priority'),
      description: new TranslatableMarkup('1 High, 2 Medium or 3 Low; 0 clears it. Any other value saves nothing.'),
      required: FALSE,
    ),
    'time_estimate' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Time estimate'),
      description: new TranslatableMarkup('Estimated effort in seconds, e.g. 23400 for 6h 30m; 0 clears it. A negative value saves nothing.'),
      required: FALSE,
    ),
    'origin' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Origin'),
      description: new TranslatableMarkup('The source issue the work came from, an absolute http or https URL of at most 2048 characters, trimmed; empty clears it. Any other value saves nothing.'),
      required: FALSE,
    ),
    'environments_add' => new ListInputDefinition(
      label: new TranslatableMarkup('Environments to add'),
      description: new TranslatableMarkup('Names or UUIDs of environments of the ticket’s project, e.g. the deployment target. Existing environments are kept.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Environment'),
        description: new TranslatableMarkup('One environment name or UUID.'),
        constraints: ['NotBlank' => []],
      ),
    ),
    'environments_remove' => new ListInputDefinition(
      label: new TranslatableMarkup('Environments to remove'),
      description: new TranslatableMarkup('Names or UUIDs of environments to remove; ones the ticket lacks are ignored. Every other environment is kept.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Environment'),
        description: new TranslatableMarkup('One environment name or UUID.'),
        constraints: ['NotBlank' => []],
      ),
    ),
    'referenced_tickets_add' => new ListInputDefinition(
      label: new TranslatableMarkup('Referenced tickets to add'),
      description: new TranslatableMarkup('Identifiers or UUIDs of readable tickets, e.g. a deployment’s batch. Existing references are kept.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Ticket'),
        description: new TranslatableMarkup('One ticket identifier or UUID.'),
        constraints: ['NotBlank' => []],
      ),
    ),
    'referenced_tickets_remove' => new ListInputDefinition(
      label: new TranslatableMarkup('Referenced tickets to remove'),
      description: new TranslatableMarkup('Identifiers or UUIDs of referenced tickets to remove; tickets not referenced are ignored. Every other reference is kept.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Ticket'),
        description: new TranslatableMarkup('One ticket identifier or UUID.'),
        constraints: ['NotBlank' => []],
      ),
    ),
    'reviewers_add' => new ListInputDefinition(
      label: new TranslatableMarkup('Reviewers to add'),
      description: new TranslatableMarkup('Reviewer user UUIDs to add; other reviewers stay. Omitted, null and empty lists change nothing.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Reviewer'),
        description: new TranslatableMarkup('One active workspace user’s UUID.'),
        constraints: ['NotBlank' => []],
      ),
    ),
    'reviewers_remove' => new ListInputDefinition(
      label: new TranslatableMarkup('Reviewers to remove'),
      description: new TranslatableMarkup('Reviewer user UUIDs to remove; other reviewers stay. Omitted, null and empty lists change nothing.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Reviewer'),
        description: new TranslatableMarkup('One active workspace user’s UUID.'),
        constraints: ['NotBlank' => []],
      ),
    ),
    'links_add' => new ListInputDefinition(
      label: new TranslatableMarkup('Links'),
      description: new TranslatableMarkup('Links to add or retitle by exact URI. Omitted title keeps it; empty title clears it. Other links stay.'),
      required: FALSE,
      item_definition: new MapInputDefinition(
        label: new TranslatableMarkup('Link'),
        description: new TranslatableMarkup('One link.'),
        property_definitions: [
          'uri' => new InputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('URI'),
            description: new TranslatableMarkup('The link target, e.g. a merge request URL.'),
            constraints: ['NotBlank' => []],
          ),
          'title' => new InputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Title'),
            description: new TranslatableMarkup('The link text.'),
            required: FALSE,
          ),
        ],
      ),
    ),
    'links_remove' => new ListInputDefinition(
      label: new TranslatableMarkup('Links to remove'),
      description: new TranslatableMarkup('Exact URIs to remove; absent URIs and empty lists change nothing.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('URI'),
        description: new TranslatableMarkup('One stored link URI.'),
        constraints: ['NotBlank' => []],
      ),
    ),
    'blocked_by_add' => new ListInputDefinition(
      label: new TranslatableMarkup('Blockers to add'),
      description: new TranslatableMarkup('Identifiers or UUIDs of readable, open tickets of the same project this ticket waits for. Existing blockers are kept; a refused blocker refuses the whole call.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Ticket'),
        description: new TranslatableMarkup('One ticket identifier or UUID.'),
        constraints: ['NotBlank' => []],
      ),
    ),
    'blocked_by_remove' => new ListInputDefinition(
      label: new TranslatableMarkup('Blockers to remove'),
      description: new TranslatableMarkup('Identifiers or UUIDs of blockers to remove; tickets that are not blockers are ignored. Every other blocker is kept.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Ticket'),
        description: new TranslatableMarkup('One ticket identifier or UUID.'),
        constraints: ['NotBlank' => []],
      ),
    ),
    'base_branch' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Base branch'),
      description: new TranslatableMarkup('Set it only when the requester asked for it. Branch the work is based on and merges into, e.g. develop; a valid git branch name, else nothing is saved. Refused on a ticket with a parent, unless the same call clears the parent. Empty clears it, so the base branch is the parent’s branch, else the project’s default branch, else main. Refused while a run is active (running, or claimed within its lease), in review, or when closed.'),
      required: FALSE,
    ),
    'parent' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Parent'),
      description: new TranslatableMarkup('Identifier or UUID of a readable ticket of the same project that creates no cycle, else nothing is saved; empty clears it. The ticket’s base branch follows the parent’s branch; refused on a ticket with a base_branch of its own, unless the same call clears it. Refused while a run is active (running, or claimed within its lease), in review, or when closed.'),
      required: FALSE,
    ),
    'milestone' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Milestone'),
      description: new TranslatableMarkup('Name or UUID of a milestone of the ticket’s project (bakers_milestone_list), else nothing is saved; empty clears it. Sub-tickets without one inherit it.'),
      required: FALSE,
    ),
  ],
  // The outputs come from TicketOutputFields.
)]
final class TicketUpdate extends ToolBase {

  use TicketInputTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $saved = $this->writer()->update($values['ticket'], $values, $this->currentUser);
    // BbTicket::preSave() refills a cleared assignee from the conductor.
    $message = ($values['assignee'] ?? NULL) === '' && !$saved->get('assignee_user_id')->isEmpty()
      ? new TranslatableMarkup("Ticket updated; the assignee was refilled from the conductor's owner.")
      : new TranslatableMarkup('Ticket updated.');
    return ExecutableResult::success($message, $this->ticketOutput($saved));
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // Ticket and field access depend on the values; the writer checks both.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
