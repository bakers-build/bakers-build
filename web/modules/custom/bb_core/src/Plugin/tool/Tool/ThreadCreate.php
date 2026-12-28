<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\bb_core\Entity\BbConductorInterface;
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
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Creates a thread on one of the caller's own runners.
 */
#[Tool(
  id: 'bakers_thread_create',
  label: new TranslatableMarkup('Create a thread'),
  description: new TranslatableMarkup('Creates a thread (agent conversation) on one of your own runners, in that runner’s project. It stays new until bakers_thread_start. Only the runner’s owner may do this.'),
  operation: ToolOperation::Write,
  permission: 'view bb_project',
  input_definitions: [
    'conductor' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Runner'),
      description: new TranslatableMarkup('The UUID of your runner, from bakers_conductor_list.'),
      constraints: ['NotBlank' => []],
    ),
    'title' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Title'),
      description: new TranslatableMarkup('What the thread is about, at most 255 characters.'),
      constraints: ['NotBlank' => []],
    ),
    'ticket' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Ticket'),
      description: new TranslatableMarkup('Ticket identifier (e.g. BAKERS-15) or UUID in the runner’s project, when the thread is about one.'),
      required: FALSE,
    ),
    'labels' => new ListInputDefinition(
      label: new TranslatableMarkup('Labels'),
      description: new TranslatableMarkup('Label names. agent:<alias> chooses the agent and runtime:<alias> the environment, both by the runner’s aliases; without them the thread runs the default agent on the host. An unknown alias ends the thread. Fixed once it starts.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Label'),
        description: new TranslatableMarkup('One label name.'),
        constraints: ['NotBlank' => []],
      ),
    ),
  ],
  output_definitions: [
    'uuid' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('UUID'),
      description: new TranslatableMarkup('The thread UUID.'),
    ),
    'state' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('State'),
      description: new TranslatableMarkup('The state after the call.'),
    ),
  ],
)]
final class ThreadCreate extends ToolBase {

  use TicketInputTrait;
  use ProjectInputTrait;
  use ThreadToolTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $conductor = $this->entities()->getStorage('bb_conductor')->load($this->readableId('bb_conductor', $values['conductor'], 'Runner'));
    assert($conductor instanceof BbConductorInterface);
    $ticket = (string) ($values['ticket'] ?? '');
    $thread = $this->lifecycle()->create($this->currentUser, $conductor, $values['title'], $ticket === '' ? NULL : $this->readableTicket($ticket), $values['labels'] ?? []);
    return ExecutableResult::success(new TranslatableMarkup('Thread created.'), [
      'uuid' => $thread->uuid(),
      'state' => $thread->getThreadState(),
    ]);
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // ThreadLifecycle lets only the runner's owner create one.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
