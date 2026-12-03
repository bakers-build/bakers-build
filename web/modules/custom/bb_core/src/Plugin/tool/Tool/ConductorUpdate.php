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
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Sets whether the machine daemon starts a conductor after a boot or login.
 */
#[Tool(
  id: 'bakers_conductor_update',
  label: new TranslatableMarkup('Update a conductor'),
  description: new TranslatableMarkup('Sets the autostart flag of a conductor you own, addressed by UUID (see bakers_conductor_list): whether the machine daemon starts it after a boot or login. Only the owner may change it.'),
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
      description: new TranslatableMarkup('Whether the machine daemon starts this conductor.'),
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
  ],
)]
final class ConductorUpdate extends ToolBase {

  use TicketInputTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $storage = $this->entities()->getStorage('bb_conductor');
    $ids = $storage->getQuery()->accessCheck(TRUE)->condition('uuid', $values['conductor'])->range(0, 1)->execute();
    $conductor = $ids ? $storage->load(reset($ids)) : NULL;
    if (!$conductor instanceof BbConductorInterface || !$conductor->access('view', $this->currentUser)) {
      throw new \InvalidArgumentException(sprintf('Conductor %s does not exist or is not readable.', $values['conductor']));
    }
    // The field access (owner only) is the rule; it also gates the entity.
    if (!$conductor->access('update', $this->currentUser) || !$conductor->get('autostart')->access('edit', $this->currentUser)) {
      throw new \InvalidArgumentException(sprintf('You may not change conductor %s: only its owner may set autostart.', $values['conductor']));
    }
    $conductor->set('autostart', $values['autostart'])->save();
    return ExecutableResult::success(new TranslatableMarkup('Conductor updated.'), [
      'uuid' => $conductor->uuid(),
      'autostart' => (bool) $conductor->get('autostart')->value,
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
