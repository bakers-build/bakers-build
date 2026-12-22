<?php

declare(strict_types=1);

namespace Drupal\bb_core\Conductor;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Entity\BbConductorInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Finds an account's conductor by its registration id.
 *
 * Used by ConductorRegistrar, the public entry point.
 */
final class ConductorLookup {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly HeartbeatRegistrationResolver $registration,
  ) {}

  /**
   * Loads the owner's conductor by conductor_id, or NULL when none exists.
   */
  public function owned(AccountInterface $owner, string $conductorId): ?BbConductorInterface {
    $storage = $this->entityTypeManager->getStorage('bb_conductor');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('owner_user_id', $owner->id())
      ->condition('conductor_id', $conductorId)
      ->range(0, 1)
      ->execute();
    if ($ids === []) {
      return NULL;
    }
    $conductor = $storage->load(reset($ids));
    return $conductor instanceof BbConductorInterface ? $conductor : NULL;
  }

  /**
   * Whether the account owns the conductor and may still register it.
   */
  public function serves(BbConductorInterface $conductor, AccountInterface $account): bool {
    $projectId = (int) $conductor->get('project_id')->target_id;
    return $conductor->isOwnedBy($account) && $projectId > 0 && $this->registration->mayRegister($account, $projectId);
  }

  /**
   * Resolves the caller's conductor; see ConductorRegistrar::callerConductor().
   */
  public function forCaller(string $registrationId, AccountInterface $account, bool $requireActive): BbConductorInterface {
    $conductor = $registrationId === '' ? NULL : $this->owned($account, $registrationId);
    if ($conductor === NULL && !$this->isRegistered($registrationId)) {
      throw new NotFoundHttpException('No such runner.');
    }
    if ($conductor === NULL || !$this->serves($conductor, $account)) {
      throw new AccessDeniedHttpException('Only the owner of the runner, with access to its project, may use it.');
    }
    if ($requireActive && !(bool) $conductor->get('active')->value) {
      throw new AccessDeniedHttpException('The runner is inactive.');
    }
    return $conductor;
  }

  /**
   * Whether anyone holds the registration id.
   */
  private function isRegistered(string $registrationId): bool {
    return $registrationId !== '' && (int) $this->entityTypeManager->getStorage('bb_conductor')->getQuery()
      ->accessCheck(FALSE)
      ->condition('conductor_id', $registrationId)
      ->count()
      ->execute() > 0;
  }

}
