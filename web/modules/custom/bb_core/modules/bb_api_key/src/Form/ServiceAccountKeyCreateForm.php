<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Issues an additional key for an existing, active service account.
 *
 * Opened from the Service Accounts listing (rotation: create the new key
 * here first, update CI variables, then revoke the old one from the same
 * row).
 */
final class ServiceAccountKeyCreateForm extends OneTimeKeyFormBase {

  /**
   * Issues the key.
   */
  protected ServiceAccountManager $serviceAccountManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->serviceAccountManager = $container->get(ServiceAccountManager::class);
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_service_account_key_create_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?UserInterface $user = NULL): array {
    $form['#cache']['max-age'] = 0;
    $form['#theme'] = 'bb_create_dialog';
    $form_state->set('user', $user);

    $result = $this->issued($form_state);
    if ($result !== NULL) {
      return $this->buildResult(
        $form,
        (string) $this->t('This secret is shown once. Save it now, update the CI variable, verify the new key works, then revoke the old one from the list.'),
        $result,
      );
    }

    $form['nonce'] = $this->nonceElement($form_state);

    $form['key_label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Key name'),
      '#description' => $this->t('Shown in the key list, e.g. the pipeline or CI variable that uses this key.'),
      '#maxlength' => 255,
      '#required' => TRUE,
      '#picker_region' => 'lines',
    ];
    // Not required: a ticked box needs no date, and validateExpiry() refuses a
    // missing one otherwise.
    $form['expires'] = ['#required' => FALSE] + $this->expiresElement($this->t('UTC date. Choose any day from tomorrow through one year from today; defaults to 90 days out.'));
    $form['never_expires'] = $this->neverExpiresElement();
    $form['actions'] = $this->actionsElement($this->t('Create API key'));
    $this->attachDialogHtmx($form);
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (is_array($form_state->get('result'))) {
      return;
    }
    $this->validateExpiry($form_state);
  }

  /**
   * {@inheritdoc}
   */
  protected function nonceCollection(): string {
    return 'bb_service_account_key_nonce';
  }

  /**
   * {@inheritdoc}
   */
  protected function nonceBinding(FormStateInterface $form_state): array {
    return [
      'uid' => (int) $this->currentUser()->id(),
      'user' => (int) $form_state->get('user')?->id(),
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function issue(FormStateInterface $form_state): ?array {
    try {
      $issued = $this->serviceAccountManager->issueKey($form_state->get('user'), $this->postedExpiry($form_state), $this->currentUser(), (string) $form_state->getValue('key_label'));
    }
    catch (\Throwable $error) {
      $this->logger('bb_api_key')->error('Service-account key issuance failed: @class', ['@class' => get_class($error)]);
      $this->messenger()->addError($this->t('The key could not be created. Try again.'));
      return NULL;
    }
    return [
      'client_id' => (string) $issued['consumer']->get('client_id')->value,
      'secret' => (string) $issued['secret'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function fallbackUrl(): ?Url {
    $workspace = $this->getRequest()->attributes->get('bb_workspace');
    return $workspace instanceof BbWorkspaceInterface
      ? Url::fromRoute('view.bb_service_accounts.settings', ['bb_workspace' => $workspace->getSlug()])
      : NULL;
  }

}
