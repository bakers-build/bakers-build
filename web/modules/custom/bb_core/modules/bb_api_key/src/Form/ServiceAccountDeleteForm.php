<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Form;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\bb_core\Account\AccountDeletion;
use Drupal\bb_core\Conductor\MachineRemovalGuard;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Form\AccountDeleteFormBase;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirms deleting a service account, naming what goes with it.
 */
final class ServiceAccountDeleteForm extends AccountDeleteFormBase {

  public function __construct(
    protected ServiceAccountManager $serviceAccountManager,
    AccountDeletion $deletion,
    MachineRemovalGuard $machineGuard,
  ) {
    parent::__construct($deletion, $machineGuard);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(ServiceAccountManager::class),
      $container->get(AccountDeletion::class),
      $container->get('bb_core.machine_removal_guard'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_service_account_delete_form';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Delete the service account @name?', ['@name' => $this->account?->getDisplayName()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('The keys and tokens of @name are revoked and the account is removed. This cannot be undone.', ['@name' => $this->account?->getDisplayName()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    $workspace = $this->getRequest()->attributes->get('bb_workspace');
    return $workspace instanceof BbWorkspaceInterface
      ? Url::fromRoute('view.bb_service_accounts.settings', ['bb_workspace' => $workspace->getSlug()])
      : Url::fromRoute('<front>');
  }

  /**
   * {@inheritdoc}
   */
  protected function deleteAccount(UserInterface $user): void {
    $this->serviceAccountManager->delete($user, $this->currentUser());
  }

  /**
   * {@inheritdoc}
   */
  protected function deletedMessage(string $name): TranslatableMarkup {
    return $this->t('Service account %name deleted.', ['%name' => $name]);
  }

}
