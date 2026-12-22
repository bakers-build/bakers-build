<?php

declare(strict_types=1);

namespace Drupal\bb_core\Hook;

use Drupal\bb_core\Ticket\TicketOutputFields;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;

/**
 * Adds the shared ticket fields to the ticket tools' output definitions.
 */
final class TicketToolHooks {

  /**
   * Implements hook_tool_info_alter().
   *
   * An attribute cannot call the field table, so the fields join here.
   *
   * @param array<string, \Drupal\tool\Tool\ToolDefinition> $definitions
   *   Tool definitions keyed by tool id.
   */
  #[Hook('tool_info_alter')]
  public function toolInfoAlter(array &$definitions): void {
    foreach ($definitions as $id => $definition) {
      $fields = TicketOutputFields::definitions($id);
      $list = $id === 'bakers_ticket_list' ? $definition->getOutputDefinition('tickets') : NULL;
      if ($list instanceof ListOutputDefinition) {
        // Its ticket fields belong to a row, not to the result.
        $row = $list->getItemDefinition();
        assert($row instanceof MapOutputDefinition);
        $row->setPropertyDefinitions($fields + $row->getPropertyDefinitions());
        continue;
      }
      foreach ($fields as $name => $field) {
        $definition->addOutputDefinition($name, $field);
      }
    }
  }

}
