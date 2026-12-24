<?php

declare(strict_types=1);

namespace Drupal\bb_core\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Account\AccountDeletion;
use Drupal\bb_core\Account\UnknownUser;
use Drupal\user\UserInterface;

/**
 * Keeps the "Unknown user" in place and deletes accounts through one service.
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
    // Any other delete would leave tickets and comments without an author.
    if (!$user->isSyncing()) {
      throw new EntityStorageException('An account is deleted through AccountDeletion only, which keeps what it wrote.');
    }
  }

  /**
   * Implements hook_user_cancel_methods_alter().
   *
   * Leaves the methods that block an account.
   *
   * @param array<string, mixed> $methods
   *   The cancel methods.
   */
  #[Hook('user_cancel_methods_alter')]
  public function userCancelMethodsAlter(array &$methods): void {
    unset($methods['user_cancel_reassign'], $methods['user_cancel_delete']);
  }

  /**
   * Implements hook_entity_operation().
   *
   * The people list offers only Edit otherwise.
   *
   * @return array<string, array<string, mixed>>
   *   The operations to add.
   */
  #[Hook('entity_operation')]
  public function entityOperation(EntityInterface $entity, CacheableMetadata $cacheability): array {
    if (!$entity instanceof UserInterface) {
      return [];
    }
    $access = $entity->access('delete', NULL, TRUE);
    $cacheability->addCacheableDependency($access);
    if (!$access->isAllowed()) {
      return [];
    }
    // A plain link: core's people list renders without the shell, so there is
    // no overlay to open the dialog in.
    return [
      'delete' => [
        'title' => new TranslatableMarkup('Delete'),
        'url' => $entity->toUrl('cancel-form'),
        'weight' => 100,
      ],
    ];
  }

  /**
   * Implements hook_ENTITY_TYPE_access() for user.
   */
  #[Hook('user_access')]
  public function userAccess(UserInterface $user, string $operation, AccountInterface $account): AccessResultInterface {
    if ($operation !== 'delete') {
      return AccessResult::neutral();
    }
    return AccessResult::forbiddenIf(AccountDeletion::protection($user, $account) !== NULL)->cachePerUser()->addCacheableDependency($user);
  }

}
