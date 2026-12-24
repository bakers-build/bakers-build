<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\user\UserInterface;

/**
 * Shows a service account under the name its creator typed.
 */
final class ServiceAccountNameHooks {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * The name inside a generated account name, else the whole account name.
   */
  public static function derive(string $accountName): string {
    return (string) preg_replace('/^service-(.+)-[0-9a-f]{8}$/', '$1', $accountName);
  }

  /**
   * Implements hook_user_presave().
   *
   * An account made without a typed name still gets one, so no list shows a
   * blank row.
   */
  #[Hook('user_presave')]
  public function userPresave(UserInterface $user): void {
    $name = ServiceAccountManager::NAME_FIELD;
    if ($user->isNew() && !$user->get(ServiceAccountManager::MARKER_FIELD)->isEmpty() && $user->get($name)->isEmpty()) {
      $user->set($name, self::derive($user->getAccountName()));
    }
  }

  /**
   * Implements hook_user_format_name_alter().
   *
   * A service account shows the name its creator typed; the generated account
   * name stays available as getAccountName().
   */
  #[Hook('user_format_name_alter')]
  public function userFormatNameAlter(string|\Stringable &$name, AccountInterface $account): void {
    if ($account->isAnonymous()) {
      return;
    }
    $user = $account instanceof UserInterface ? $account : $this->entityTypeManager->getStorage('user')->load($account->id());
    $typed = $user instanceof UserInterface ? (string) $user->get(ServiceAccountManager::NAME_FIELD)->value : '';
    if ($typed !== '') {
      $name = $typed;
    }
  }

}
