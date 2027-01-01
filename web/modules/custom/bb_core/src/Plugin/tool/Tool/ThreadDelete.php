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
 * Deletes a thread and its runs.
 */
#[Tool(
  id: 'bakers_thread_delete',
  label: new TranslatableMarkup('Delete a thread'),
  description: new TranslatableMarkup('Deletes a thread and its runs for good, so its conversation can no longer be resumed. Only a thread that is new, or ended with its last run closed; end any other first. Files, branch and conversation on the runner’s machine stay; a worktree that was kept there is named in the result. Only the runner’s owner may do this, or the thread’s owner once the runner was deleted.'),
  operation: ToolOperation::Write,
  destructive: TRUE,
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
    'branch' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Branch'),
      description: new TranslatableMarkup('The branch of its own worktree, which stays, or null when it had none.'),
      nullable: TRUE,
    ),
    'worktree' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Worktree'),
      description: new TranslatableMarkup('The last known path of its worktree on the runner’s machine when the runner kept it, or null.'),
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
final class ThreadDelete extends ToolBase {

  use TicketInputTrait;
  use ThreadToolTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $thread = $this->readableThread($values['thread']);
    // Read first: the runs that know it go with the thread.
    $worktree = $this->worktreeOutput($thread);
    $this->lifecycle()->delete($thread, $this->currentUser);
    return ExecutableResult::success(new TranslatableMarkup('Thread deleted.'), $worktree);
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
