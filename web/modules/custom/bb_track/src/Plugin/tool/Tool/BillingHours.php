<?php

declare(strict_types=1);

namespace Drupal\bb_track\Plugin\tool\Tool;

use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Access\BbWorkspaceReadScope;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Statistics\Period\PeriodRange;
use Drupal\bb_track\Statistics\BillingReport;
use Drupal\bb_track\WorkTimeRules;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Open, draft and billed hours of one workspace per account and project.
 */
#[Tool(
  id: 'bakers_billing_hours',
  label: new TranslatableMarkup('Read billing hours'),
  description: new TranslatableMarkup('Returns the hours of one workspace between two civil dates per billing account and project, in seconds: open (billable and on no billing sheet; time on a non-billable account is never open), draft (on a draft sheet) and billed (on a billed sheet). Hours are recorded and approved, non-voided worklogs by work date, as in the billing report. The caller must manage billing in the workspace.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'workspace' => new InputDefinition('string', new TranslatableMarkup('Workspace'), new TranslatableMarkup('Workspace UUID.')),
    'from' => new InputDefinition('string', new TranslatableMarkup('From'), new TranslatableMarkup('First day, Y-m-d.')),
    'to' => new InputDefinition('string', new TranslatableMarkup('To'), new TranslatableMarkup('Last day, Y-m-d, inclusive.')),
    'project' => new InputDefinition('string', new TranslatableMarkup('Project'), new TranslatableMarkup('Project UUID of the workspace; default all.'), required: FALSE),
  ],
  output_definitions: [
    'accounts' => new ListOutputDefinition(
      label: new TranslatableMarkup('Accounts'),
      description: new TranslatableMarkup('Billing accounts by name; "No billing account" has a null uuid.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Account'),
        description: new TranslatableMarkup('uuid, name, external_id, hours, open, draft, billed and projects, each project with uuid (null when deleted), name, hours, open, draft and billed.'),
      ),
    ),
  ],
)]
final class BillingHours extends ToolBase {

  use BillingSheetToolTrait {
    create as sheetToolCreate;
  }

  /**
   * The billing report the figures come from.
   */
  protected BillingReport $report;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = static::sheetToolCreate($container, $configuration, $plugin_id, $plugin_definition);
    $instance->report = $container->get('bb_track.billing_report');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $workspace = $this->load('bb_workspace', $values['workspace'] ?? NULL);
    if (!$workspace instanceof BbWorkspaceInterface || !$this->sheets->mayManage($this->currentUser, $workspace)) {
      throw new \InvalidArgumentException('Workspace not found.');
    }
    $from = WorkTimeRules::date($values['from']);
    $to = WorkTimeRules::date($values['to']);
    if ($to < $from) {
      throw new \InvalidArgumentException('From must not be after to.');
    }
    $period = new PeriodRange('custom', $from, $to, $from . ' – ' . $to, 'day', FALSE);
    $accounts = [];
    $filters = $this->projectFilter($workspace, $values['project'] ?? NULL);
    foreach ($this->report->build($workspace, $period, $filters, 'account') as $node) {
      $accounts[] = $this->figures($node) + [
        'external_id' => (string) $node['external_id'] === '' ? NULL : $node['external_id'],
        'projects' => array_map($this->figures(...), $node['children']),
      ];
    }
    usort($accounts, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
    return ExecutableResult::success(new TranslatableMarkup('@count accounts.', ['@count' => count($accounts)]), ['accounts' => $accounts]);
  }

  /**
   * The report's project filter: none, or one project of the workspace.
   *
   * @return array{project?: list<int>}
   *   The filter.
   *
   * @throws \InvalidArgumentException
   *   "Workspace not found." for a project the caller may not filter by.
   */
  private function projectFilter(BbWorkspaceInterface $workspace, mixed $uuid): array {
    if (empty($uuid)) {
      return [];
    }
    $project = $this->load('bb_project', $uuid);
    // Another person's private project is refused as if it did not exist.
    if (!$project instanceof BbProjectInterface || (int) $project->getGroup()?->getWorkspace()?->id() !== (int) $workspace->id()
      || ($project->get(BbWorkspaceReadScope::PROJECT_TEAMS_FIELD)->isEmpty() && (int) $project->get('owner_user_id')->target_id !== (int) $this->currentUser->id())) {
      throw new \InvalidArgumentException('Workspace not found.');
    }
    return ['project' => [(int) $project->id()]];
  }

  /**
   * The name and sums of a report node.
   *
   * @param array<string, mixed> $node
   *   An account or project node of the billing report.
   *
   * @return array<string, mixed>
   *   uuid, name, hours, open, draft and billed.
   */
  private function figures(array $node): array {
    return [
      'uuid' => $node['entity'] instanceof EntityInterface ? $node['entity']->uuid() : NULL,
      'name' => (string) $node['label'],
      'hours' => $node['hours'],
      'open' => $node['open'],
      'draft' => $node['draft'],
      'billed' => $node['billed'],
    ];
  }

  /**
   * Loads an entity by UUID, or NULL.
   */
  private function load(string $type, mixed $uuid): ?EntityInterface {
    return is_string($uuid) && Uuid::isValid($uuid) ? $this->repository->loadEntityByUuid($type, $uuid) : NULL;
  }

}
