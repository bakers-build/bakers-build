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
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Changes the title of a thread, and its ticket and context before it starts.
 */
#[Tool(
  id: 'bakers_thread_update',
  label: new TranslatableMarkup('Update a thread'),
  description: new TranslatableMarkup('Changes a thread’s title in every state, and its ticket and context only while it is new; fields left out keep their values, and one refused value saves nothing. Runner, worktree and labels cannot be changed. An open terminal tab keeps the old title. Only the runner’s owner may do this. Returns the saved values.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  permission: 'view bb_project',
  input_definitions: [
    'thread' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Thread'),
      description: new TranslatableMarkup('Thread UUID, e.g. from bakers_thread_list.'),
      constraints: ['NotBlank' => []],
    ),
    'title' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Title'),
      description: new TranslatableMarkup('The new title, at most 255 characters.'),
      required: FALSE,
    ),
    'ticket' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Ticket'),
      description: new TranslatableMarkup('Identifier or UUID of a ticket in the thread’s project; empty clears it. Only while the thread is new.'),
      required: FALSE,
    ),
    'context' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Context'),
      description: new TranslatableMarkup('What its agent should know from the start, as in bakers_thread_create; replaces the whole text, empty clears it. Only while the thread is new.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'uuid' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('UUID'),
      description: new TranslatableMarkup('The thread UUID.'),
    ),
    'title' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Title'),
      description: new TranslatableMarkup('The thread title.'),
    ),
    'state' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('State'),
      description: new TranslatableMarkup('new, waiting (for its runner), running or ended.'),
    ),
    'ticket' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Ticket'),
      description: new TranslatableMarkup('The identifier of the ticket it is about, or null.'),
      nullable: TRUE,
    ),
    'context' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Context'),
      description: new TranslatableMarkup('What its agent is told at the start, or null.'),
      nullable: TRUE,
    ),
  ],
)]
final class ThreadUpdate extends ToolBase {

  use TicketInputTrait;
  use ThreadToolTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $thread = $this->readableThread($values['thread']);
    // A field left out arrives as NULL, one to clear as an empty string.
    $changes = [];
    if (isset($values['title'])) {
      $changes['title'] = (string) $values['title'];
    }
    if (isset($values['ticket'])) {
      $changes['ticket'] = $values['ticket'] === '' ? NULL : $this->readableTicket($values['ticket']);
    }
    if (isset($values['context'])) {
      $changes['context'] = (string) $values['context'];
    }
    $saved = $this->lifecycle()->update($thread, $this->currentUser, $changes);
    return ExecutableResult::success(new TranslatableMarkup('Thread updated.'), array_intersect_key(
      $this->threadOutput($saved),
      ['uuid' => 1, 'title' => 1, 'state' => 1, 'ticket' => 1],
    ) + ['context' => $saved->getContext()]);
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // ThreadLifecycle checks who may change the thread.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
