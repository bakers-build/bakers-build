<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\bb_core\Entity\BbThread;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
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
 * Lists the threads of one readable project or ticket, newest first.
 */
#[Tool(
  id: 'bakers_thread_list',
  label: new TranslatableMarkup('List threads'),
  description: new TranslatableMarkup('Lists the threads (agent conversations) of one readable project or ticket, newest first, with runner and state. bakers.build stores no messages.'),
  operation: ToolOperation::Read,
  permission: 'view bb_project',
  input_definitions: [
    'project' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Project'),
      description: new TranslatableMarkup('Project identifier prefix (e.g. BAKERS) or UUID.'),
      constraints: ['NotBlank' => []],
    ),
    'ticket' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Ticket'),
      description: new TranslatableMarkup('Only the threads about this ticket of the project: identifier (e.g. BAKERS-15) or UUID.'),
      required: FALSE,
    ),
    'limit' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Limit'),
      description: new TranslatableMarkup('Rows per page, 1-100; default 50.'),
      required: FALSE,
    ),
    'offset' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Offset'),
      description: new TranslatableMarkup('Rows to skip; default 0.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'threads' => new ListOutputDefinition(
      label: new TranslatableMarkup('Threads'),
      description: new TranslatableMarkup('The readable threads of this page.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Thread'),
        description: new TranslatableMarkup('One thread.'),
        property_definitions: [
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
          'project' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Project'),
            description: new TranslatableMarkup('The project UUID.'),
          ),
          'ticket' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Ticket'),
            description: new TranslatableMarkup('The identifier of the ticket it is about, or null.'),
            nullable: TRUE,
          ),
          'conductor' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Runner'),
            description: new TranslatableMarkup('The UUID of its runner, or null once that was deleted.'),
            nullable: TRUE,
          ),
          'conductor_label' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Runner label'),
            description: new TranslatableMarkup('The label of its runner, or null.'),
            nullable: TRUE,
          ),
          'owner' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Owner'),
            description: new TranslatableMarkup('The display name of its owner, or null.'),
            nullable: TRUE,
          ),
          'created' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Created'),
            description: new TranslatableMarkup('ISO 8601 time.'),
          ),
        ],
      ),
    ),
    'next_offset' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Next offset'),
      description: new TranslatableMarkup('The offset of the next page, or null on the last page.'),
      nullable: TRUE,
    ),
  ],
)]
final class ThreadList extends ToolBase {

  use TicketInputTrait;
  use ProjectInputTrait;
  use PagedQueryTrait;
  use ThreadToolTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $storage = $this->entities()->getStorage('bb_thread');
    $query = $storage->getQuery()->accessCheck(TRUE)
      ->condition('project_id', $this->readableProject($values['project'])->id())
      ->sort('id', 'DESC');
    $ticket = (string) ($values['ticket'] ?? '');
    if ($ticket !== '') {
      $query->condition('ticket_id', $this->readableTicket($ticket)->id());
    }
    [$ids, $next] = $this->page($query, $values);
    $threads = [];
    foreach ($storage->loadMultiple($ids) as $thread) {
      assert($thread instanceof BbThread);
      $threads[] = $this->threadOutput($thread);
    }
    return ExecutableResult::success(new TranslatableMarkup('@count threads found.', ['@count' => count($threads)]), [
      'threads' => $threads,
      'next_offset' => $next,
    ]);
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // The access-checked queries in doExecute() narrow to readable rows.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
