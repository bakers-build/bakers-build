<?php

declare(strict_types=1);

namespace Drupal\bb_core\Hook;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\bb_core\Account\UnknownUser;
use Drupal\user\UserInterface;

/**
 * Keeps the "Unknown user" account blocked, nameless to a person and in place.
 */
final class UnknownUserHooks {

  /**
   * Implements hook_user_presave().
   */
  #[Hook('user_presave')]
  public function userPresave(UserInterface $user): void {
    if (!UnknownUser::matches($user)) {
      return;
    }
    if ($user->isActive() || $user->getAccountName() !== UnknownUser::NAME || (string) $user->getEmail() !== '' || (string) $user->get('pass')->value !== '' || $user->getRoles(TRUE) !== []) {
      throw new EntityStorageException('The unknown user stays blocked and unnamed: it is the author of what deleted accounts wrote.');
    }
  }

  /**
   * Implements hook_user_predelete().
   */
  #[Hook('user_predelete')]
  public function userPredelete(UserInterface $user): void {
    if (UnknownUser::matches($user)) {
      throw new EntityStorageException('The unknown user cannot be deleted: it is the author of what deleted accounts wrote.');
    }
  }

}
