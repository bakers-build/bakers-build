<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Plugin\tool\Tool;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListInputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Hands the groups and teams of one provisioner to another, as a lead.
 */
#[Tool(
  id: 'bakers_ownership_hand_over',
  label: new TranslatableMarkup('Hand over ownership'),
  description: new TranslatableMarkup('Workspace leads only: makes another active provisioner service account of the same workspace the owner of groups and teams a provisioner owns, with every right ownership carries (group webhooks, project placement); the old account keeps none. Memberships do not change.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  // Any workspace rank has it; ServiceAccountProvisioner::handOver() rules.
  permission: 'view bb_workspace',
  input_definitions: [
    'from' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('From'),
      description: new TranslatableMarkup('UUID of the provisioner service account that owns the items; it may be disabled.'),
      constraints: ['NotBlank' => []],
    ),
    'to' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('To'),
      description: new TranslatableMarkup('UUID of the active provisioner service account of the same workspace that becomes the owner.'),
      constraints: ['NotBlank' => []],
    ),
    'items' => new ListInputDefinition(
      label: new TranslatableMarkup('Items'),
      description: new TranslatableMarkup('UUIDs of the groups and teams to hand over; omit to hand over all that "from" owns in its workspace.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Item'),
        description: new TranslatableMarkup('One group or team UUID.'),
      ),
    ),
  ],
  output_definitions: [
    'items' => new ListOutputDefinition(
      label: new TranslatableMarkup('Items'),
      description: new TranslatableMarkup('UUIDs of the groups and teams handed over.'),
      item_definition: new OutputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Item'),
        description: new TranslatableMarkup('One group or team UUID.'),
      ),
    ),
  ],
)]
final class OwnershipHandOver extends ServiceAccountToolBase {

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $from = $this->manageableAccount((string) $values['from']);
    $to = $this->manageableAccount((string) $values['to']);
    $items = array_map($this->groupOrTeam(...), array_values($values['items'] ?? []));
    $handed = $this->provisioner->handOver($from, $to, $items, $this->currentUser);
    return ExecutableResult::success(new TranslatableMarkup('Handed over @count items.', ['@count' => count($handed)]), [
      'items' => array_map(static fn (ContentEntityInterface $item): string => (string) $item->uuid(), $handed),
    ]);
  }

  /**
   * A group or team by UUID; handOver() decides whether it may move.
   *
   * @throws \InvalidArgumentException
   */
  private function groupOrTeam(mixed $uuid): ContentEntityInterface {
    foreach (['bb_group', 'bb_team'] as $type) {
      $found = $this->entities->getStorage($type)->loadByProperties(['uuid' => (string) $uuid]);
      $item = reset($found);
      if ($item instanceof ContentEntityInterface) {
        return $item;
      }
    }
    throw new \InvalidArgumentException(sprintf("'%s' is not a group or team the provisioner owns in its workspace.", (string) $uuid));
  }

}
