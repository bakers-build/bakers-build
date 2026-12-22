<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\og\Og;
use Drupal\og\OgMembershipInterface;
use Drupal\user\UserInterface;

/**
 * A user's team rows as the user tools return them.
 *
 * Needs the `$readScope` property and `entities()` of the using tool.
 */
trait UserTeamsTrait {

  use WorkspaceRankTrait;

  /**
   * The user's teams the caller may read, with the user's workspace rank.
   *
   * @return array<array<string, string|null>>
   *   Team rows, by name.
   */
  private function teams(UserInterface $user): array {
    $readable = $this->readScope->membershipGroupIds($this->currentUser)['bb_team'] ?? [];
    if ($readable === []) {
      return [];
    }
    $membership_ids = $this->entities()->getStorage('og_membership')->getQuery()->accessCheck(FALSE)
      ->condition('entity_type', 'bb_team')
      ->condition('entity_id', $readable, 'IN')
      ->condition('uid', $user->id())
      ->condition('state', OgMembershipInterface::STATE_ACTIVE)
      ->execute();
    $memberships = $this->entities()->getStorage('og_membership')->loadMultiple($membership_ids);
    $ids = array_map(static fn ($membership) => $membership instanceof OgMembershipInterface ? $membership->getGroupId() : 0, $memberships);
    $teams = [];
    foreach ($this->entities()->getStorage('bb_team')->loadMultiple($ids) as $team) {
      assert($team instanceof ContentEntityInterface);
      $workspace = $team->get('workspace_id')->entity;
      $teams[] = [
        'uuid' => (string) $team->uuid(),
        'label' => (string) $team->label(),
        'workspace' => $workspace?->uuid(),
        'role' => $workspace ? $this->rank(Og::getMembership($workspace, $user)) : NULL,
      ];
    }
    usort($teams, static fn (array $a, array $b): int => strcmp($a['label'], $b['label']));
    return $teams;
  }

}
