<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbThread;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Reads one thread.
 */
#[Tool(
  id: 'bakers_thread_read',
  label: new TranslatableMarkup('Read a thread'),
  description: new TranslatableMarkup('Reads one thread (agent conversation) of a project you can read: title, runner, state, ticket, the context it started with, labels, why it failed, its branch and a worktree that was kept. bakers.build stores no messages.'),
  operation: ToolOperation::Read,
  permission: 'view bb_project',
  input_definitions: [
    'thread' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Thread'),
      description: new TranslatableMarkup('Thread UUID, e.g. from bakers_thread_list.'),
      constraints: ['NotBlank' => []],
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
    'context' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Context'),
      description: new TranslatableMarkup('What its agent was told at the start, or null.'),
      nullable: TRUE,
    ),
    'labels' => new ListOutputDefinition(
      label: new TranslatableMarkup('Labels'),
      description: new TranslatableMarkup('The label names.'),
      item_definition: new OutputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Label'),
        description: new TranslatableMarkup('A label name.'),
      ),
    ),
    'reason' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Reason'),
      description: new TranslatableMarkup('Why the newest run of an ended thread failed, or null.'),
      nullable: TRUE,
    ),
    'branch' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Branch'),
      description: new TranslatableMarkup('The branch of its own worktree, or null when it has none.'),
      nullable: TRUE,
    ),
    'worktree' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Worktree'),
      description: new TranslatableMarkup('The last known path of its worktree on the runner’s machine when the runner kept it after the thread, or null.'),
      nullable: TRUE,
    ),
    'worktree_reason' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Worktree reason'),
      description: new TranslatableMarkup('Why the runner kept the worktree, or null.'),
      nullable: TRUE,
    ),
  ],
)]
final class ThreadRead extends ToolBase {

  use TicketInputTrait;
  use ThreadToolTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $thread = $this->readableThread($values['thread']);
    $run = $this->newestRun($thread);
    // A resume refused before it had a worktree says nothing about a kept one.
    $placed = $this->newestRun($thread, 'worktree_path');
    $kept = (string) $placed?->get('worktree_kept')->value;
    return ExecutableResult::success(new TranslatableMarkup('Thread read.'), $this->threadOutput($thread) + [
      'context' => $thread->getContext(),
      'labels' => array_map(static fn (EntityInterface $label): string => (string) $label->label(), $thread->get('labels')->referencedEntities()),
      'reason' => $thread->getThreadState() === 'ended' ? $run?->failureReason() : NULL,
      'branch' => $thread->getBranchName(),
      'worktree' => $kept === '' ? NULL : $placed?->get('worktree_path')->value,
      'worktree_reason' => $kept === '' ? NULL : $kept,
    ]);
  }

  /**
   * The newest run, with a value in the field if given, or NULL.
   *
   * Whoever reads the thread may know how it ended.
   */
  private function newestRun(BbThread $thread, ?string $field = NULL): ?BbRunInterface {
    $storage = $this->entities()->getStorage('bb_run');
    $query = $storage->getQuery()->accessCheck(FALSE)->condition('thread_id', $thread->id())->sort('id', 'DESC')->range(0, 1);
    if ($field !== NULL) {
      $query->exists($field);
    }
    $ids = $query->execute();
    $run = $ids ? $storage->load(reset($ids)) : NULL;
    return $run instanceof BbRunInterface ? $run : NULL;
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // Reading depends on the thread; doExecute() checks it.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
