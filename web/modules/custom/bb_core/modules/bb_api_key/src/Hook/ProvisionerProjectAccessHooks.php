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
 * Update only: no delete, and `teams` stays an editor's field
 * (BbProjectAccessControlHandler::checkFieldAccess()), so it cannot move a
 * project out of a team.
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
