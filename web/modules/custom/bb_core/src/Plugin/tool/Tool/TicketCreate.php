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

/**
 * Creates a ticket with a Markdown description and its terms by name.
 */
#[Tool(
  id: 'bakers_ticket_create',
  label: new TranslatableMarkup('Create a ticket'),
  description: new TranslatableMarkup('Creates a ticket in a project, in its workflow’s initial state. Type and recipe are term names of the project’s workspace, created there when missing and the caller may. An assignee user UUID assigns that user when they may be assigned in the project’s workspace; otherwise the ticket is created unassigned and the message says so. Each reviewer user UUID adds that user as a reviewer when they may review in the project’s workspace; otherwise it adds no one and the message says so. Each blocker (ticket identifier or UUID) must be a readable, open ticket of the same project; otherwise no ticket is created. An optional priority is 1 (High), 2 (Medium) or 3 (Low); any other value creates nothing. An optional time estimate is in seconds; a negative one creates nothing. An optional origin is the absolute http(s) URL of the source issue; any other value creates nothing. Returns the new ticket’s UUID, identifier, state, assignee and reviewers (each with UUID, name and mail) and URL.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  permission: 'view bb_ticket',
  input_definitions: [
    'title' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Title'),
      description: new TranslatableMarkup('The ticket title, stored verbatim.'),
      constraints: ['NotBlank' => []],
    ),
    'workflow' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Workflow'),
      description: new TranslatableMarkup('The workflow id, e.g. bb_work.'),
      constraints: ['NotBlank' => []],
    ),
    'project' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Project'),
      description: new TranslatableMarkup('Project identifier prefix (e.g. BAKERS) or UUID.'),
      constraints: ['NotBlank' => []],
    ),
    'description' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Description'),
      description: new TranslatableMarkup('Markdown source; raw HTML is stripped.'),
      required: FALSE,
      constraints: ['MediaType' => ['type' => 'text/markdown']],
    ),
    'type' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Type'),
      description: new TranslatableMarkup('Ticket type name, e.g. feature or bug.'),
      required: FALSE,
    ),
    'recipe' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Recipe'),
      description: new TranslatableMarkup('Recipe name, e.g. matt.'),
      required: FALSE,
    ),
    'parent' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Parent'),
      description: new TranslatableMarkup('Parent ticket identifier or UUID, in the same project. The ticket is then based on the parent’s branch and takes no base_branch.'),
      required: FALSE,
    ),
    'branch_name' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Branch name'),
      description: new TranslatableMarkup('Git branch for a carrier ticket, e.g. release/1.2; omit to derive it from the identifier and title. Fixed after creation.'),
      required: FALSE,
    ),
    'base_branch' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Base branch'),
      description: new TranslatableMarkup('Leave it empty; set it only when the requester asked for it. Branch the work is based on and merges into, e.g. develop; a valid git branch name, else nothing is created. Refused together with parent. Omitted, the base branch is the parent’s branch, else the project’s default branch, else main.'),
      required: FALSE,
    ),
    'assignee' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Assignee'),
      description: new TranslatableMarkup('UUID of the user to assign, when they may be assigned in the project’s workspace.'),
      required: FALSE,
    ),
    'reviewers' => new ListInputDefinition(
      label: new TranslatableMarkup('Reviewers'),
      description: new TranslatableMarkup('UUIDs of the users to add as reviewers, each when they may review in the project’s workspace.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Reviewer'),
        description: new TranslatableMarkup('One user UUID.'),
        constraints: ['NotBlank' => []],
      ),
    ),
    'blocked_by' => new ListInputDefinition(
      label: new TranslatableMarkup('Blocked by'),
      description: new TranslatableMarkup('Identifiers or UUIDs of readable, open tickets of the same project the new ticket waits for. A refused blocker creates nothing.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Ticket'),
        description: new TranslatableMarkup('One ticket identifier or UUID.'),
        constraints: ['NotBlank' => []],
      ),
    ),
    'priority' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Priority'),
      description: new TranslatableMarkup('1 High, 2 Medium or 3 Low; omit for none. Any other value creates nothing.'),
      required: FALSE,
    ),
    'time_estimate' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Time estimate'),
      description: new TranslatableMarkup('Estimated effort in seconds, e.g. 23400 for 6h 30m; 0 or omitted for none. A negative value creates nothing.'),
      required: FALSE,
    ),
    'origin' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Origin'),
      description: new TranslatableMarkup('The source issue the work came from, an absolute http or https URL of at most 2048 characters, trimmed; empty or omitted for none. Any other value creates nothing.'),
      required: FALSE,
    ),
  ],
  // The outputs come from TicketOutputFields.
)]
final class TicketCreate extends ToolBase {

  use TicketInputTrait;

  /**
   * {@inheritdoc}
   *
   * One message for an unknown and an unacceptable user, so the response
   * reveals no account.
   */
  protected function doExecute(array $values): ExecutableResult {
    $ticket = $this->writer()->create($values, $this->currentUser);
    [$unassigned, $unreviewed] = $this->leftOut($ticket, $values);
    $message = $unassigned
      ? new TranslatableMarkup('Ticket created without an assignee: no such user can be assigned in this workspace.')
      : new TranslatableMarkup('Ticket created.');
    if ($unreviewed) {
      $message = new TranslatableMarkup('@created Not every reviewer was added: no such user can be a reviewer in this workspace.', ['@created' => $message]);
    }
    return ExecutableResult::success($message, $this->ticketOutput($ticket));
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // Access depends on the values; the writer checks it.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
