<?php

declare(strict_types=1);

namespace Drupal\bb_core\Workspace\Transfer\Step;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Run\ActiveRuns;
use Drupal\bb_core\Workspace\Transfer\TransferContext;
use Drupal\bb_core\Workspace\Transfer\TransferInventory;
use Drupal\bb_core\Workspace\Transfer\WorkspaceTransferStepInterface;

/**
 * Moves the groups; projects and everything under them follow.
 *
 * Projects, tickets, runs, conductors, environments and track accounts
 * reach their workspace through their group and store none of their own.
 */
final class GroupStep implements WorkspaceTransferStepInterface {

  use StringTranslationTrait;

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ActiveRuns $activeRuns,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function inventory(BbWorkspaceInterface $source, BbWorkspaceInterface $target): TransferInventory {
    $inventory = new TransferInventory();
    $groups = $this->groupIds((int) $source->id());
    $inventory->count((string) $this->t('Groups'), count($groups));
    if ($groups === []) {
      return $inventory;
    }
    $projects = $this->projectNames($groups);
    $inventory->count((string) $this->t('Projects'), count($projects));
    $inventory->count((string) $this->t('Tickets'), count($this->ticketIds(array_keys($projects))));
    $active = $this->activeRuns((int) $source->id());
    if ($active > 0) {
      $inventory->warn($this->formatPlural($active,
        '1 active run keeps running; a log it writes during the transfer may stay unreadable.',
        '@count active runs keep running; a log one writes during the transfer may stay unreadable.',
      ));
    }
    $taken = array_map('mb_strtolower', $this->projectNames($this->groupIds((int) $target->id())));
    foreach ($projects as $name) {
      if (in_array(mb_strtolower($name), $taken, TRUE)) {
        $inventory->refuse($this->t('The target already has a project named %name.', ['%name' => $name]));
      }
    }
    return $inventory;
  }

  /**
   * {@inheritdoc}
   */
  public function apply(TransferContext $context): void {
    $groups = $this->groupIds((int) $context->source->id());
    if ($groups === []) {
      return;
    }
    $this->database->update('bb_group')
      ->fields(['workspace_id' => $context->target->id()])
      ->condition('id', $groups, 'IN')
      ->execute();
    $projects = array_keys($this->projectNames($groups));
    $tickets = $this->ticketIds($projects);
    $context->movedGroupIds = $groups;
    $context->movedTicketIds = $tickets;
    $context->touch('bb_group', $groups);
    $context->touch('bb_project', $projects);
    $context->touch('bb_ticket', $tickets);
  }

  /**
   * How many runs of the workspace's tickets and threads are active.
   */
  private function activeRuns(int $workspaceId): int {
    $query = $this->entityTypeManager->getStorage('bb_run')->getQuery()->accessCheck(FALSE);
    $query->condition($query->orConditionGroup()
      ->condition('ticket_id.entity.project_id.entity.group_id.entity.workspace_id', $workspaceId)
      ->condition('thread_id.entity.project_id.entity.group_id.entity.workspace_id', $workspaceId));
    return (int) $this->activeRuns->narrow($query)->count()->execute();
  }

  /**
   * The group ids of a workspace.
   *
   * @return list<int>
   *   The ids.
   */
  private function groupIds(int $workspaceId): array {
    return array_values(array_map('intval', $this->database->select('bb_group', 'g')
      ->fields('g', ['id'])
      ->condition('workspace_id', $workspaceId)
      ->execute()
      ->fetchCol()));
  }

  /**
   * Project names keyed by id, of the given groups.
   *
   * @param list<int> $groupIds
   *   The group ids.
   *
   * @return array<int, string>
   *   The names.
   */
  private function projectNames(array $groupIds): array {
    if ($groupIds === []) {
      return [];
    }
    return $this->database->select('bb_project', 'p')
      ->fields('p', ['id', 'name'])
      ->condition('group_id', $groupIds, 'IN')
      ->execute()
      ->fetchAllKeyed();
  }

  /**
   * The ticket ids of the given projects.
   *
   * @param list<int> $projectIds
   *   The project ids.
   *
   * @return list<int>
   *   The ids.
   */
  private function ticketIds(array $projectIds): array {
    if ($projectIds === []) {
      return [];
    }
    return array_values(array_map('intval', $this->database->select('bb_ticket', 't')
      ->fields('t', ['id'])
      ->condition('project_id', $projectIds, 'IN')
      ->execute()
      ->fetchCol()));
  }

}
