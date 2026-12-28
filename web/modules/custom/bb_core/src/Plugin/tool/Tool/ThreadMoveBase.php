<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\bb_core\Entity\BbThread;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;

/**
 * A tool that makes one move of a thread, for its runner's owner only.
 */
abstract class ThreadMoveBase extends ToolBase {

  use TicketInputTrait;
  use ThreadToolTrait;

  /**
   * Makes the move and returns the stored thread.
   *
   * @param \Drupal\bb_core\Entity\BbThread $thread
   *   The thread.
   * @param array<string, mixed> $values
   *   The tool's input values.
   */
  abstract protected function move(BbThread $thread, array $values): BbThread;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $thread = $this->move($this->readableThread($values['thread']), $values);
    return ExecutableResult::success(new TranslatableMarkup('The thread is @state.', ['@state' => $thread->getThreadState()]), [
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
    // ThreadLifecycle lets only the runner's owner move it.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
