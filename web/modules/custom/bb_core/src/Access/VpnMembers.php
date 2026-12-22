<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\og\OgMembershipInterface;
use Drupal\user\UserInterface;

/**
 * Who belongs in a workspace's own private network.
 *
 * The sign-in and the policy sync read the same list: whoever may not sign in
 * also loses their devices.
 */
final class VpnMembers {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * The active accounts with an active membership of any rank.
   *
   * @return array<int, string>
   *   User UUIDs by user id.
   */
  public function uuids(BbWorkspaceInterface $workspace): array {
    $memberships = $this->entityTypeManager->getStorage('og_membership')->loadByProperties([
      'entity_type' => 'bb_workspace',
      'entity_id' => (string) $workspace->id(),
      'state' => OgMembershipInterface::STATE_ACTIVE,
    ]);
    $ids = [];
    foreach ($memberships as $membership) {
      assert($membership instanceof OgMembershipInterface);
      $ids[] = (int) $membership->getOwnerId();
    }
    $uuids = [];
    foreach ($this->entityTypeManager->getStorage('user')->loadMultiple($ids) as $user) {
      if ($user instanceof UserInterface && $user->isActive()) {
        $uuids[(int) $user->id()] = (string) $user->uuid();
      }
    }
    return $uuids;
  }

}
