<?php

declare(strict_types=1);

namespace Drupal\bb_core\Hook;

use Drupal\bb_core\Ticket\TicketOutputFields;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;

/**
 * Adds the definitions the ticket tools share.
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
    if (isset($definitions['bakers_ticket_create'], $definitions['bakers_ticket_import'])) {
      // The import takes the create tool's inputs, in its order; its own win.
      $import = $definitions['bakers_ticket_import'];
      $shared = array_diff_key($definitions['bakers_ticket_create']->getInputDefinitions(), ['base_branch' => TRUE]);
      $import->set('inputDefinitions', array_replace($shared, $import->getInputDefinitions()));
    }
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
