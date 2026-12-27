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
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Lists a project's milestones.
 */
#[Tool(
  id: 'bakers_milestone_list',
  label: new TranslatableMarkup('List milestones'),
  description: new TranslatableMarkup('Returns the milestones of one readable project by planned day, those without a day last; bakers_ticket_update milestone takes such a name.'),
  operation: ToolOperation::Read,
  permission: 'view bb_project',
  input_definitions: [
    'project' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Project'),
      description: new TranslatableMarkup('The project identifier prefix, e.g. BAKERS, or UUID.'),
      constraints: ['NotBlank' => []],
    ),
  ],
  output_definitions: [
    'milestones' => new ListOutputDefinition(
      label: new TranslatableMarkup('Milestones'),
      description: new TranslatableMarkup('The project’s milestones.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Milestone'),
        description: new TranslatableMarkup('One milestone.'),
        property_definitions: [
          'uuid' => new OutputDefinition('string', new TranslatableMarkup('UUID'), new TranslatableMarkup('The milestone UUID.')),
          'name' => new OutputDefinition('string', new TranslatableMarkup('Name'), new TranslatableMarkup('The milestone name.')),
          'date' => new OutputDefinition('string', new TranslatableMarkup('Date'), new TranslatableMarkup('The planned day, YYYY-MM-DD.'), nullable: TRUE),
        ],
      ),
    ),
  ],
)]
final class MilestoneList extends ToolBase {

  use TicketInputTrait;
  use ProjectInputTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $project = $this->readableProject($values['project']);
    $storage = $this->entities()->getStorage('bb_milestone');
    $milestones = $storage->loadMultiple($storage->getQuery()->accessCheck(TRUE)->condition('project_id', $project->id())->execute());
    $rows = array_map(static function ($milestone): array {
      assert($milestone instanceof BbMilestone);
      return ['uuid' => $milestone->uuid(), 'name' => $milestone->getName(), 'date' => $milestone->getDate()];
    }, array_values($milestones));
    usort($rows, static fn (array $a, array $b): int => [$a['date'] === NULL, $a['date'], $a['name']] <=> [
      $b['date'] === NULL,
      $b['date'],
      $b['name'],
    ]);
    return ExecutableResult::success(new TranslatableMarkup('Milestones listed.'), ['milestones' => $rows]);
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // The access-checked query in doExecute() decides.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
