<?php

declare(strict_types=1);

namespace Drupal\bb_change_log\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_change_log\ChangeLog;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists what was added, changed or deleted since the caller's last number.
 */
#[Tool(
  id: 'bakers_change_list',
  label: new TranslatableMarkup('List changes'),
  description: new TranslatableMarkup('Lists the tickets, runs, threads and comments that were added, changed or deleted since your last call, in all projects you can read. Pass the returned last with the next call.'),
  operation: ToolOperation::Read,
  permission: 'view bb_ticket',
  input_definitions: [
    'last' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Last'),
      description: new TranslatableMarkup('The last of your previous call. Omit it on the first call: that returns the newest changes with full_read true.'),
      required: FALSE,
    ),
    'limit' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Limit'),
      description: new TranslatableMarkup('Log entries per call, 1-500; default 200. Several entries of one entity become one change.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'changes' => new ListOutputDefinition(
      label: new TranslatableMarkup('Changes'),
      description: new TranslatableMarkup('One line per entity; can be empty although more is true.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Change'),
        description: new TranslatableMarkup('One changed entity.'),
        property_definitions: [
          'type' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Type'),
            description: new TranslatableMarkup('bb_ticket, bb_run, bb_thread or bb_comment.'),
          ),
          'uuid' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('UUID'),
            description: new TranslatableMarkup('The entity UUID.'),
          ),
          'operation' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Operation'),
            description: new TranslatableMarkup('added, changed or deleted. A ticket moved out of your projects is deleted, one moved into them is added.'),
          ),
        ],
      ),
    ),
    'last' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Last'),
      description: new TranslatableMarkup('The number to pass with the next call.'),
    ),
    'more' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('More'),
      description: new TranslatableMarkup('Whether more changes are waiting: call again with last.'),
    ),
    'full_read' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Full read'),
      description: new TranslatableMarkup('Whether you have to read everything once, because the log cannot tell all that you missed.'),
    ),
  ],
)]
final class ChangeList extends ToolBase {

  /**
   * The log this tool reads.
   */
  protected ChangeLog $log;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->log = $container->get(ChangeLog::class);
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $limit = (int) ($values['limit'] ?? 200);
    if ($limit < 1 || $limit > 500) {
      throw new \InvalidArgumentException('limit must be 1-500.');
    }
    $last = $values['last'] ?? NULL;
    $answer = $this->log->since($last === NULL ? NULL : (int) $last, $this->currentUser, $limit);
    return ExecutableResult::success(new TranslatableMarkup('@count changes found.', ['@count' => count($answer['changes'])]), $answer);
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // The log leaves out what the account may not read.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
