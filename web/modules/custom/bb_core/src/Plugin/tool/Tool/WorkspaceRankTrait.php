<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\og\OgMembershipInterface;

/**
 * Reads the workspace rank off a membership.
 */
trait WorkspaceRankTrait {

  /**
   * The workspace OG role prefix in front of a rank.
   */
  private const RANK_PREFIX = 'bb_workspace-bb_workspace-';

  /**
   * The membership's standard workspace rank (lead, contributor, guest).
   */
  private function rank(?OgMembershipInterface $membership): ?string {
    foreach ($membership?->getRoles() ?? [] as $role) {
      if ($role->getRoleType() === 'standard' && str_starts_with((string) $role->id(), self::RANK_PREFIX)) {
        return substr((string) $role->id(), strlen(self::RANK_PREFIX));
      }
    }
    return NULL;
  }

}
