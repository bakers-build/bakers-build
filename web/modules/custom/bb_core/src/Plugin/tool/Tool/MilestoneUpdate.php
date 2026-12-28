<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Changes the name or day of a project's milestone.
 */
#[Tool(
  id: 'bakers_milestone_update',
  label: new TranslatableMarkup('Update a milestone'),
  description: new TranslatableMarkup('Changes a project’s milestone, addressed by name or UUID: its name or planned day; keys not given are kept. Needs update access to the project. Returns the saved milestone.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  permission: 'view bb_project',
  input_definitions: [
    'project' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Project'),
      description: new TranslatableMarkup('The project identifier prefix, e.g. BAKERS, or UUID.'),
      constraints: ['NotBlank' => []],
    ),
    'milestone' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Milestone'),
      description: new TranslatableMarkup('The milestone name or UUID within the project.'),
      constraints: ['NotBlank' => []],
    ),
    'name' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Name'),
      description: new TranslatableMarkup('The new name, unique in the project.'),
      required: FALSE,
      constraints: ['NotBlank' => []],
    ),
    'date' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Date'),
      description: new TranslatableMarkup('The new planned day, YYYY-MM-DD; empty clears it.'),
      required: FALSE,
    ),
  ],
)]
final class MilestoneUpdate extends ToolBase {

  use TicketInputTrait;
  use ProjectInputTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $project = $this->readableProject($values['project']);
    $this->assertWritesMilestones($project);
    $milestone = $this->readableMilestone($project, $values['milestone']);
    foreach (['name', 'date'] as $field) {
      if (isset($values[$field])) {
        $milestone->set($field, $values[$field]);
      }
    }
    $this->assertValid($milestone);
    $milestone->save();
    return ExecutableResult::success(new TranslatableMarkup('Milestone updated.'), $this->milestoneOutput($milestone));
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // Needs the project; doExecute() checks it.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
