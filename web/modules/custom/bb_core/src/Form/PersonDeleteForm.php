<?php

declare(strict_types=1);

namespace Drupal\bb_core\Form;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\bb_core\Account\AccountDeletion;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirms deleting a person, in place of core's cancel form.
 */
final class PersonDeleteForm extends AccountDeleteFormBase {

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get(AccountDeletion::class), $container->get('bb_core.machine_removal_guard'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_person_delete_form';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Delete the account of @name?', ['@name' => $this->account?->getDisplayName()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('@name is signed out everywhere, their API keys and tokens are revoked and the account is removed. This cannot be undone.', ['@name' => $this->account?->getDisplayName()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    return Url::fromRoute('entity.user.collection');
  }

  /**
   * {@inheritdoc}
   */
  protected function consequences(array $effects): array {
    $lines = parent::consequences($effects);
    if ($effects['workspaces'] !== []) {
      $names = implode(', ', array_map(static fn ($workspace): string => (string) $workspace->label(), $effects['workspaces']));
      array_unshift($lines['neutral'], $this->t('The person leaves these workspaces and their teams: @names.', ['@names' => $names]));
    }
    $lines['attention'][] = $this->t("Billed worklogs lose the person's name too. To keep it, block the account instead.");
    return $lines;
  }

  /**
   * {@inheritdoc}
   */
  protected function deleteAccount(UserInterface $user): void {
    $this->deletion->delete($user, $this->currentUser());
  }

  /**
   * {@inheritdoc}
   */
  protected function deletedMessage(string $name): TranslatableMarkup {
    return $this->t('The account of %name was deleted.', ['%name' => $name]);
  }

}
