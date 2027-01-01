<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\bb_core\Conductor\ActivitySwitch;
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
 * Sets a conductor's autostart, and enables or disables it.
 */
#[Tool(
  id: 'bakers_conductor_update',
  label: new TranslatableMarkup('Update a conductor'),
  description: new TranslatableMarkup('Changes a conductor, addressed by UUID (see bakers_conductor_list); give autostart, active or both. Only the owner may set autostart; active may also be set by an admin of the workspace of the service account that owns it.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  permission: 'view bb_conductor',
  input_definitions: [
    'conductor' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Conductor'),
      description: new TranslatableMarkup('The conductor UUID.'),
      constraints: ['NotBlank' => []],
    ),
    'autostart' => new InputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Autostart'),
      description: new TranslatableMarkup('Whether the machine daemon starts this conductor after a boot or login.'),
      required: FALSE,
    ),
    'active' => new InputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Active'),
      description: new TranslatableMarkup('false disables the conductor: it gets no new work and its open tickets move to another one of the same owner; runs in flight go on. true enables it.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'uuid' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('UUID'),
      description: new TranslatableMarkup('The conductor UUID.'),
    ),
    'autostart' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Autostart'),
      description: new TranslatableMarkup('The saved autostart flag.'),
    ),
    'active' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Active'),
      description: new TranslatableMarkup('Whether the conductor gets work now; false also while its machine is disabled.'),
    ),
  ],
)]
final class ConductorUpdate extends ToolBase {

  use TicketInputTrait;
  use ConductorInputTrait;

  /**
   * Enables and disables the conductor.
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
    $autostart = $values['autostart'] ?? NULL;
    $active = $values['active'] ?? NULL;
    if ($autostart === NULL && $active === NULL) {
      throw new \InvalidArgumentException('Give autostart or active.');
    }
    $conductor = $this->readableConductor($values['conductor']);
    // The field access (owner only) is the rule; it also gates the entity.
    if ($autostart !== NULL && (!$conductor->access('update', $this->currentUser) || !$conductor->get('autostart')->access('edit', $this->currentUser))) {
      throw new \InvalidArgumentException(sprintf('You may not change conductor %s: only its owner may set autostart.', $values['conductor']));
    }
    // First, because it may refuse: one refused value writes neither.
    if ($active !== NULL) {
      $this->activitySwitch->set($conductor, $active, $this->currentUser);
      $conductor = $this->readableConductor($values['conductor']);
    }
    if ($autostart !== NULL) {
      $conductor->set('autostart', $autostart)->save();
    }
    return ExecutableResult::success(new TranslatableMarkup('Conductor updated.'), [
      'uuid' => $conductor->uuid(),
      'autostart' => (bool) $conductor->get('autostart')->value,
      'active' => $conductor->isActive(),
    ]);
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // Update and field access depend on the row; doExecute() checks both.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
