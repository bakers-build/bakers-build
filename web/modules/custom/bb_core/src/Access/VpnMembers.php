<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\og\OgMembershipInterface;
use Drupal\user\UserInterface;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Who belongs in a private network: its owner's and all attached workspaces'.
 *
 * The sign-in and the policy sync read the same list: whoever may not sign in
 * also loses their devices.
 */
final class VpnMembers {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly VpnSharing $sharing,
  ) {}

  /**
   * The members of the network a workspace owns.
   *
   * @return array<int, string>
   *   User UUIDs by user id.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException
   *   When an attached workspace has no member: the sync would delete the
   *   devices of everyone missing in a short answer.
   */
  public function uuids(BbWorkspaceInterface $owner): array {
    $uuids = $this->ofWorkspace($owner);
    foreach ($this->sharing->attached($owner) as $workspace) {
      $members = $this->ofWorkspace($workspace);
      if ($members === []) {
        throw new ServiceUnavailableHttpException(NULL, 'The members of an attached workspace cannot be read.');
      }
      $uuids += $members;
    }
    return $uuids;
  }

  /**
   * The active accounts with an active membership of any rank in a workspace.
   *
   * @return array<int, string>
   *   User UUIDs by user id.
   */
  public function ofWorkspace(BbWorkspaceInterface $workspace): array {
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
