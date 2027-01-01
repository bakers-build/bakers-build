<?php

declare(strict_types=1);

namespace Drupal\bb_oauth_device;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * The confirmed devices of an account, as their stored tokens.
 */
final class DeviceSessions {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * The tokens of one device, only if the account confirmed it.
   *
   * @return \Drupal\Core\Entity\EntityInterface[]
   *   The device's tokens; empty for an unknown or another account's device.
   */
  public function tokens(AccountInterface $account, string $device): array {
    if ($device === '' || $account->isAnonymous()) {
      return [];
    }
    return $this->entityTypeManager->getStorage('oauth2_token')->loadByProperties([
      'auth_user_id' => $account->id(),
      'bb_device_id' => $device,
    ]);
  }

  /**
   * Signs a device out: none of its tokens is accepted any more.
   *
   * @return bool
   *   Whether the account had such a device.
   */
  public function signOut(AccountInterface $account, string $device): bool {
    $tokens = $this->tokens($account, $device);
    $this->entityTypeManager->getStorage('oauth2_token')->delete($tokens);
    return $tokens !== [];
  }

}
