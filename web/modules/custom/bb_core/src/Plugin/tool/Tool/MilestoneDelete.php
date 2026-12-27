<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Removes a project's milestone.
 */
#[Tool(
  id: 'bakers_milestone_delete',
  label: new TranslatableMarkup('Delete a milestone'),
  description: new TranslatableMarkup('Removes a project’s milestone, addressed by name or UUID; tickets that had it keep everything else. Refused while a billing account has a fee for it. Needs update access to the project. Returns the removed milestone’s UUID and name.'),
  operation: ToolOperation::Write,
  destructive: TRUE,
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
  ],
  output_definitions: [
    'uuid' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('UUID'),
      description: new TranslatableMarkup('The removed milestone’s UUID.'),
    ),
    'name' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Name'),
      description: new TranslatableMarkup('The removed milestone’s name.'),
    ),
  ],
)]
final class MilestoneDelete extends ToolBase {

  use TicketInputTrait;
  use ProjectInputTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $project = $this->readableProject($values['project']);
    $this->assertWritesMilestones($project);
    $milestone = $this->readableMilestone($project, $values['milestone']);
    $output = ['uuid' => $milestone->uuid(), 'name' => $milestone->getName()];
    // EntityDeleteRules clears it on tickets and keeps one that has a fee.
    try {
      $milestone->delete();
    }
    catch (EntityStorageException $error) {
      throw new \InvalidArgumentException(sprintf('Milestone %s has a fee on a billing account; remove the fee first.', $milestone->getName()), 0, $error);
    }
    return ExecutableResult::success(new TranslatableMarkup('Milestone deleted.'), $output);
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
