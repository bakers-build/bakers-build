<?php

declare(strict_types=1);

namespace Drupal\bb_oauth_device\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_oauth_device\DeviceSessions;
use Drupal\user\UserInterface;

/**
 * Route access to a person's devices: theirs alone, administrators included.
 */
final class DeviceAccess {

  public function __construct(
    private readonly DeviceSessions $devices,
  ) {}

  /**
   * The list: the path user must be the current account.
   */
  public function personal(RouteMatchInterface $route_match, AccountInterface $account): AccessResultInterface {
    $user = $route_match->getParameter('user');
    return AccessResult::allowedIf($user instanceof UserInterface
      && $account->isAuthenticated()
      && (int) $user->id() === (int) $account->id())->addCacheContexts(['user', 'url.path']);
  }

  /**
   * The sign-out form: the device must be the current account's as well.
   */
  public function signOut(RouteMatchInterface $route_match, AccountInterface $account): AccessResultInterface {
    return $this->personal($route_match, $account)->andIf(
      AccessResult::allowedIf($this->devices->tokens($account, (string) $route_match->getRawParameter('device')) !== [])
        ->addCacheTags(['oauth2_token']),
    );
  }

}
