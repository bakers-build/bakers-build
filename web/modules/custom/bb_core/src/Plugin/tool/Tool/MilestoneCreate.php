<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbMilestone;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Creates a milestone on a project.
 */
#[Tool(
  id: 'bakers_milestone_create',
  label: new TranslatableMarkup('Create a milestone'),
  description: new TranslatableMarkup('Creates a milestone on a project: a name unique in the project and an optional planned day. Needs update access to the project. Afterwards bakers_ticket_update milestone takes its name. Returns the saved milestone.'),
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
    'name' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Name'),
      description: new TranslatableMarkup('The milestone name, unique in the project.'),
      constraints: ['NotBlank' => []],
    ),
    'date' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Date'),
      description: new TranslatableMarkup('The planned day, YYYY-MM-DD.'),
      required: FALSE,
    ),
  ],
)]
final class MilestoneCreate extends ToolBase {

  use TicketInputTrait;
  use ProjectInputTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $project = $this->readableProject($values['project']);
    $this->assertWritesMilestones($project);
    $milestone = $this->entities()->getStorage('bb_milestone')->create([
      'project_id' => $project->id(),
      'name' => $values['name'],
      'date' => $values['date'] ?? NULL,
    ]);
    assert($milestone instanceof BbMilestone);
    $this->assertValid($milestone);
    $milestone->save();
    return ExecutableResult::success(new TranslatableMarkup('Milestone created.'), $this->milestoneOutput($milestone));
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
