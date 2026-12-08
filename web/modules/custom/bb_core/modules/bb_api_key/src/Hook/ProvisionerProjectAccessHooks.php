<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_api_key\ServiceAccountProvisioner;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbTeamInterface;

/**
 * Lets a provisioner update the projects of the teams it owns.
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
   * Implements hook_ENTITY_TYPE_access() for bb_project.
   */
  #[Hook('bb_project_access')]
  public function projectAccess(BbProjectInterface $project, string $operation, AccountInterface $account): AccessResultInterface {
    if ($operation !== 'update') {
      return AccessResult::neutral();
    }
    $teams = $project->get('teams')->referencedEntities();
    $owned = array_any($teams, fn ($team): bool => $team instanceof BbTeamInterface && $this->provisioner->ownsTeam($account, $team));
    $result = $owned ? AccessResult::allowed() : AccessResult::neutral();
    $result->cachePerUser()->addCacheableDependency($project);
    foreach ($teams as $team) {
      $result->addCacheableDependency($team);
    }
    return $result;
  }

}
