<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\bb_core\Entity\BbThread;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Lets the runner open an ended thread again.
 */
#[Tool(
  id: 'bakers_thread_resume',
  label: new TranslatableMarkup('Resume a thread'),
  description: new TranslatableMarkup('Resumes an ended thread: it then waits for its runner to open the same agent with the thread’s own conversation. If that is not possible, the thread ends again and bakers_thread_read gives the reason. Only the runner’s owner may do this.'),
  operation: ToolOperation::Write,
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
    'state' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('State'),
      description: new TranslatableMarkup('The state after the call.'),
    ),
  ],
)]
final class ThreadResume extends ThreadMoveBase {

  /**
   * {@inheritdoc}
   */
  protected function move(BbThread $thread, array $values): BbThread {
    return $this->lifecycle()->resume($thread, $this->currentUser);
  }

}
