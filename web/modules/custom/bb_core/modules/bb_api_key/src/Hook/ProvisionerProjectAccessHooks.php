<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\UserSession;
use Drupal\bb_api_key\ServiceAccountProvisioner;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbTeamInterface;

/**
 * Lets a provisioner read and update the team projects of its bound workspace.
 *
 * Update only, no delete. It may place a project in a team it owns or adopted
 * (ServiceAccountProvisioner::placesInTeam()) and add such a team to a project
 * it updates; BbProvisionerTeamsAddOnly keeps it from removing any team.
 */
final class ProvisionerProjectAccessHooks {

  public function __construct(
    private readonly ServiceAccountProvisioner $provisioner,
  ) {}

  /**
   * Implements hook_bb_workspace_read_scope_see_all_alter().
   *
   * Loads only the user entity, so no access-checked query re-enters the read
   * scope being resolved.
   *
   * @param array<int> $workspace_ids
   *   The see-all workspace ids.
   * @param int $uid
   *   The account being resolved.
   */
  #[Hook('bb_workspace_read_scope_see_all_alter')]
  public function readScopeSeeAllAlter(array &$workspace_ids, int $uid): void {
    $bound = $this->provisioner->boundWorkspaceIdOf(new UserSession(['uid' => $uid]));
    if ($bound !== NULL) {
      $workspace_ids[] = $bound;
    }
  }

  /**
   * Implements hook_bb_project_team_placement_alter().
   */
  #[Hook('bb_project_team_placement_alter')]
  public function projectTeamPlacementAlter(bool &$allowed, BbTeamInterface $team, AccountInterface $account): void {
    $allowed = $allowed || $this->provisioner->placesInTeam($account, $team);
  }

  /**
   * Implements hook_entity_field_access_alter().
   *
   * Opens a saved project's `teams` to a provisioner that may update it; the
   * handler keeps the field to project editors otherwise.
   *
   * @param array<string, \Drupal\Core\Access\AccessResultInterface> $grants
   *   The access results, by module; `:default` is the handler's.
   * @param array<string, mixed> $context
   *   The operation, field definition, account and items.
   */
  #[Hook('entity_field_access_alter')]
  public function entityFieldAccessAlter(array &$grants, array $context): void {
    $project = $context['items']?->getEntity();
    if ($context['operation'] !== 'edit'
      || $context['field_definition']->getName() !== 'teams'
      || !$project instanceof BbProjectInterface
      || $project->isNew()
      || $this->provisioner->boundWorkspaceIdOf($context['account']) === NULL) {
      return;
    }
    $update = $project->access('update', $context['account'], TRUE);
    if ($update->isAllowed()) {
      $grants[':default'] = AccessResult::allowed()->addCacheableDependency($update);
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_access() for bb_project.
   */
  #[Hook('bb_project_access')]
  public function projectAccess(BbProjectInterface $project, string $operation, AccountInterface $account): AccessResultInterface {
    if ($operation !== 'update') {
      return AccessResult::neutral();
    }
    $teams = $project->get('teams')->referencedEntities();
    $managed = array_any($teams, fn ($team): bool => $team instanceof BbTeamInterface && $this->provisioner->managesTeam($account, $team));
    $result = $managed ? AccessResult::allowed() : AccessResult::neutral();
    $result->cachePerUser()->addCacheableDependency($project);
    foreach ($teams as $team) {
      $result->addCacheableDependency($team);
    }
    return $result;
  }

}
