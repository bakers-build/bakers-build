<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\bb_core\Conductor\ActivitySwitch;
use Drupal\bb_core\Entity\BbMachineInterface;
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
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Enables or disables a machine.
 */
#[Tool(
  id: 'bakers_machine_update',
  label: new TranslatableMarkup('Update a machine'),
  description: new TranslatableMarkup('Enables or disables a machine, addressed by UUID (see bakers_machine_list). Allowed for its owner, and for an admin of the workspace of the service account that owns it.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  permission: 'view bb_machine',
  input_definitions: [
    'machine' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Machine'),
      description: new TranslatableMarkup('The machine UUID.'),
      constraints: ['NotBlank' => []],
    ),
    'active' => new InputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Active'),
      description: new TranslatableMarkup('false disables the machine: none of its conductors gets new work and their open tickets move to other ones of the same owner; runs in flight go on. true enables it, and each conductor returns to its own state.'),
    ),
  ],
  output_definitions: [
    'uuid' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('UUID'),
      description: new TranslatableMarkup('The machine UUID.'),
    ),
    'active' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Active'),
      description: new TranslatableMarkup('Whether the machine is enabled now.'),
    ),
  ],
)]
final class MachineUpdate extends ToolBase {

  use TicketInputTrait;

  /**
   * Enables and disables the machine.
   */
  protected ActivitySwitch $activitySwitch;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->activitySwitch = $container->get(ActivitySwitch::class);
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $storage = $this->entities()->getStorage('bb_machine');
    $ids = $storage->getQuery()->accessCheck(TRUE)->condition('uuid', $values['machine'])->range(0, 1)->execute();
    $machine = $ids ? $storage->load(reset($ids)) : NULL;
    if (!$machine instanceof BbMachineInterface || !$machine->access('view', $this->currentUser)) {
      throw new \InvalidArgumentException(sprintf('Machine %s does not exist or is not readable.', $values['machine']));
    }
    $this->activitySwitch->set($machine, $values['active'], $this->currentUser);
    return ExecutableResult::success(new TranslatableMarkup('Machine updated.'), [
      'uuid' => $machine->uuid(),
      'active' => $values['active'],
    ]);
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // Access depends on the row; doExecute() checks it.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
