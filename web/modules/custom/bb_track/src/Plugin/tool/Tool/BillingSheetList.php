<?php

declare(strict_types=1);

namespace Drupal\bb_track\Plugin\tool\Tool;

use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Lists the billing sheets of one workspace the caller manages.
 */
#[Tool(
  id: 'bakers_billing_sheet_list',
  label: new TranslatableMarkup('List billing sheets'),
  description: new TranslatableMarkup('Lists the billing sheets of one workspace, newest first, optionally of one project or billing account, by state and by period overlap. Give a workspace, project or account; the caller must manage billing there.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'workspace' => new InputDefinition('string', new TranslatableMarkup('Workspace'), new TranslatableMarkup('Workspace UUID.'), required: FALSE),
    'project' => new InputDefinition('string', new TranslatableMarkup('Project'), new TranslatableMarkup('Project UUID.'), required: FALSE),
    'account' => new InputDefinition('string', new TranslatableMarkup('Billing account'), new TranslatableMarkup('Billing account UUID.'), required: FALSE),
    'state' => new InputDefinition('string', new TranslatableMarkup('State'), new TranslatableMarkup('draft, billed or voided.'), required: FALSE),
    'from' => new InputDefinition('string', new TranslatableMarkup('From'), new TranslatableMarkup('Keep sheets whose period ends on or after this day, Y-m-d.'), required: FALSE),
    'to' => new InputDefinition('string', new TranslatableMarkup('To'), new TranslatableMarkup('Keep sheets whose period starts on or before this day, Y-m-d.'), required: FALSE),
    'limit' => new InputDefinition('integer', new TranslatableMarkup('Limit'), new TranslatableMarkup('Rows per page, 1-100; default 50.'), required: FALSE),
    'offset' => new InputDefinition('integer', new TranslatableMarkup('Offset'), new TranslatableMarkup('Rows to skip; default 0.'), required: FALSE),
  ],
  output_definitions: [
    'sheets' => new ListOutputDefinition(
      label: new TranslatableMarkup('Billing sheets'),
      description: new TranslatableMarkup('The page, newest first.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Billing sheet'),
        description: new TranslatableMarkup('One sheet.'),
        property_definitions: [
          'uuid' => new OutputDefinition('string', new TranslatableMarkup('UUID'), new TranslatableMarkup('Sheet UUID.')),
          'number' => new OutputDefinition('string', new TranslatableMarkup('Number'), new TranslatableMarkup('BS-YYYY-NNNN.')),
          'state' => new OutputDefinition('string', new TranslatableMarkup('State'), new TranslatableMarkup('draft, billed or voided.')),
          'account' => new MapOutputDefinition(new TranslatableMarkup('Account'), new TranslatableMarkup('uuid and name.')),
          'project' => new MapOutputDefinition(new TranslatableMarkup('Project'), new TranslatableMarkup('uuid and name, or null.'), nullable: TRUE),
          'period_from' => new OutputDefinition('string', new TranslatableMarkup('From'), new TranslatableMarkup('First day, Y-m-d.')),
          'period_to' => new OutputDefinition('string', new TranslatableMarkup('To'), new TranslatableMarkup('Last day, Y-m-d.')),
          'seconds' => new OutputDefinition('integer', new TranslatableMarkup('Seconds'), new TranslatableMarkup('Total time.')),
          'amount' => new OutputDefinition('integer', new TranslatableMarkup('Amount'), new TranslatableMarkup('Cents, or null.'), nullable: TRUE),
          'external_reference' => new OutputDefinition('string', new TranslatableMarkup('External reference'), new TranslatableMarkup('Set when billed.'), nullable: TRUE),
        ],
      ),
    ),
    'total' => new OutputDefinition('integer', new TranslatableMarkup('Total'), new TranslatableMarkup('Sheets matching, all pages.')),
    'next_offset' => new OutputDefinition('integer', new TranslatableMarkup('Next offset'), new TranslatableMarkup('Offset of the next page, or null on the last page.'), nullable: TRUE),
  ],
)]
final class BillingSheetList extends ToolBase {

  use BillingSheetToolTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $filters = $this->scope($values);
    foreach (['state', 'from', 'to'] as $key) {
      if (!empty($values[$key])) {
        $filters[$key] = (string) $values[$key];
      }
    }
    $limit = (int) ($values['limit'] ?? 50);
    $offset = (int) ($values['offset'] ?? 0);
    if ($limit < 1 || $limit > 100 || $offset < 0) {
      throw new \InvalidArgumentException('limit must be 1-100 and offset 0 or more.');
    }
    $page = $this->sheets->list($filters, $limit, $offset);
    return ExecutableResult::success(new TranslatableMarkup('@count billing sheets.', ['@count' => count($page['rows'])]), [
      'sheets' => $page['rows'],
      'total' => $page['total'],
      'next_offset' => $offset + $limit < $page['total'] ? $offset + $limit : NULL,
    ]);
  }

  /**
   * Resolves the given scopes to one managed workspace and its filters.
   *
   * @param array<string, mixed> $values
   *   The tool inputs.
   *
   * @return array{workspace: int, account?: int, project?: int}
   *   Entity ids.
   *
   * @throws \InvalidArgumentException
   */
  private function scope(array $values): array {
    $filters = [];
    $workspaces = [];
    if (!empty($values['account'])) {
      $account = $this->managedAccount($values['account']);
      $filters['account'] = (int) $account->id();
      $workspaces[] = $this->workspaceOf($account);
    }
    if (!empty($values['project'])) {
      $project = $this->entity('bb_project', $values['project']);
      $filters['project'] = (int) $project?->id();
      $workspaces[] = $project instanceof BbProjectInterface ? $project->getGroup()?->getWorkspace() : NULL;
    }
    if (!empty($values['workspace'])) {
      $workspaces[] = $this->entity('bb_workspace', $values['workspace']);
    }
    return ['workspace' => $this->managedWorkspace($workspaces)] + $filters;
  }

  /**
   * The one workspace all scopes name, when the caller manages it.
   *
   * @param list<\Drupal\Core\Entity\EntityInterface|null> $workspaces
   *   The resolved scopes' workspaces.
   *
   * @throws \InvalidArgumentException
   */
  private function managedWorkspace(array $workspaces): int {
    if ($workspaces === []) {
      throw new \InvalidArgumentException('Give a workspace, project or account.');
    }
    $ids = array_unique(array_map(static fn($workspace) => $workspace?->id(), $workspaces));
    // Several scopes must agree; a missing or foreign one is simply not found.
    $workspace = $workspaces[0];
    if (count($ids) !== 1 || !$workspace instanceof BbWorkspaceInterface || !$this->sheets->mayManage($this->currentUser, $workspace)) {
      throw new \InvalidArgumentException('Billing sheet not found.');
    }
    return (int) $workspace->id();
  }

  /**
   * Loads an entity by UUID, or NULL.
   */
  private function entity(string $type, mixed $uuid): ?EntityInterface {
    return is_string($uuid) && Uuid::isValid($uuid) ? $this->repository->loadEntityByUuid($type, $uuid) : NULL;
  }

}
