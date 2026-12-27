<?php

declare(strict_types=1);

namespace Drupal\bb_core\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Adds the shared outputs of the project, environment and milestone tools.
 *
 * ProjectInputTrait returns the values under the same names.
 */
final class ProjectToolHooks {

  /**
   * Implements hook_tool_info_alter().
   *
   * An attribute cannot call a method, so the shared outputs join here.
   *
   * @param array<string, \Drupal\tool\Tool\ToolDefinition> $definitions
   *   Tool definitions keyed by tool id.
   */
  #[Hook('tool_info_alter')]
  public function toolInfoAlter(array &$definitions): void {
    foreach ($definitions as $id => $definition) {
      $shared = match ($id) {
        'bakers_project_create', 'bakers_project_read', 'bakers_project_update' => $this->projectOutputs(),
        'bakers_environment_create', 'bakers_environment_update' => $this->environmentOutputs(),
        'bakers_milestone_create', 'bakers_milestone_update' => $this->milestoneOutputs(),
        default => [],
      };
      $definition->set('outputDefinitions', $shared + $definition->getOutputDefinitions());
    }
  }

  /**
   * The outputs of ProjectInputTrait::projectOutput().
   *
   * @return array<string, \Drupal\tool\TypedData\OutputDefinitionInterface>
   *   Output definitions keyed by name.
   */
  private function projectOutputs(): array {
    return [
      'uuid' => new OutputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('UUID'),
        description: new TranslatableMarkup('The project UUID.'),
      ),
      'key' => new OutputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Identifier prefix'),
        description: new TranslatableMarkup('The ticket identifier prefix, e.g. BAKERS.'),
      ),
      'name' => new OutputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Name'),
        description: new TranslatableMarkup('The project name.'),
      ),
      'description' => new OutputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Description'),
        description: new TranslatableMarkup('The description as Markdown source.'),
        nullable: TRUE,
      ),
      'group' => new OutputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Group'),
        description: new TranslatableMarkup('The group UUID.'),
        nullable: TRUE,
      ),
      'teams' => new ListOutputDefinition(
        label: new TranslatableMarkup('Teams'),
        description: new TranslatableMarkup('The UUIDs of the project’s teams.'),
        item_definition: new OutputDefinition(
          data_type: 'string',
          label: new TranslatableMarkup('Team'),
          description: new TranslatableMarkup('One team UUID.'),
        ),
      ),
      'repository' => new MapOutputDefinition(
        label: new TranslatableMarkup('Repository'),
        description: new TranslatableMarkup('The repository; null when unset or not viewable.'),
        nullable: TRUE,
        property_definitions: [
          'url' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('URL'),
            description: new TranslatableMarkup('The clone URL.'),
          ),
          'default_branch' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Default branch'),
            description: new TranslatableMarkup('The branch work bases on.'),
          ),
          'branch_convention' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Branch convention'),
            description: new TranslatableMarkup('The branch naming convention.'),
            nullable: TRUE,
          ),
        ],
      ),
      'coder_config' => new OutputDefinition(
        data_type: 'map',
        label: new TranslatableMarkup('Coder config'),
        description: new TranslatableMarkup('The coder configuration map; null when unset or not viewable.'),
        nullable: TRUE,
      ),
    ];
  }

  /**
   * The outputs of ProjectInputTrait::milestoneOutput().
   *
   * @return array<string, \Drupal\tool\TypedData\OutputDefinitionInterface>
   *   Output definitions keyed by name.
   */
  private function milestoneOutputs(): array {
    return [
      'uuid' => new OutputDefinition('string', new TranslatableMarkup('UUID'), new TranslatableMarkup('The milestone UUID.')),
      'name' => new OutputDefinition('string', new TranslatableMarkup('Name'), new TranslatableMarkup('The milestone name.')),
      'date' => new OutputDefinition('string', new TranslatableMarkup('Date'), new TranslatableMarkup('The planned day, YYYY-MM-DD.'), nullable: TRUE),
      'project' => new OutputDefinition('string', new TranslatableMarkup('Project'), new TranslatableMarkup('The project identifier prefix.')),
    ];
  }

  /**
   * The outputs of ProjectInputTrait::environmentOutput().
   *
   * @return array<string, \Drupal\tool\TypedData\OutputDefinitionInterface>
   *   Output definitions keyed by name.
   */
  private function environmentOutputs(): array {
    return [
      'uuid' => new OutputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('UUID'),
        description: new TranslatableMarkup('The environment UUID.'),
      ),
      'name' => new OutputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Name'),
        description: new TranslatableMarkup('The environment name.'),
      ),
      'branch' => new OutputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Branch'),
        description: new TranslatableMarkup('The branch it deploys.'),
        nullable: TRUE,
      ),
      'base_url' => new OutputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Base URL'),
        description: new TranslatableMarkup('The environment URL.'),
        nullable: TRUE,
      ),
      'project' => new OutputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Project'),
        description: new TranslatableMarkup('The project identifier prefix.'),
      ),
    ];
  }

}
