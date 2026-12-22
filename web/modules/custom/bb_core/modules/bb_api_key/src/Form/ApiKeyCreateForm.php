<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\user\UserInterface;

/**
 * Creates a self-service API key.
 */
final class ApiKeyCreateForm extends OneTimeKeyFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_api_key_create_form';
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
        (string) $this->t('This secret is shown once. Save it now — it cannot be shown again. If you lose it, revoke this key and create a new one.'),
        $result,
        ['connect' => $this->connectElement($result['client_id'])],
      );
    }

    $form['nonce'] = $this->nonceElement($form_state);

    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Name'),
      '#description' => $this->t('A name to recognize this key by, e.g. the script or pipeline it authenticates.'),
      '#maxlength' => 255,
      '#required' => TRUE,
      '#picker_region' => 'lines',
    ];
    $form['expires'] = $this->expiresElement($this->t('UTC date. Choose any day from tomorrow through one year from today; defaults to 90 days out. The key stops working at the start of the following UTC day.'));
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
    $this->validateLabel($form_state);
  }

  /**
   * {@inheritdoc}
   */
  protected function nonceCollection(): string {
    return 'bb_api_key_nonce';
  }

  /**
   * {@inheritdoc}
   */
  protected function nonceBinding(FormStateInterface $form_state): int {
    return (int) $this->currentUser()->id();
  }

  /**
   * {@inheritdoc}
   */
  protected function issue(FormStateInterface $form_state): ?array {
    try {
      $issued = $this->apiKeyManager->create(
        $this->currentUser(),
        (string) $form_state->getValue('label'),
        (int) $form_state->get('parsed_expires'),
      );
    }
    catch (\Throwable $error) {
      $this->logger('bb_api_key')->error('API key creation failed: @class', ['@class' => get_class($error)]);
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
   *
   * The key list, e.g. after a direct visit to the full-page form.
   */
  protected function fallbackUrl(): ?Url {
    $user = $this->getRequest()->attributes->get('user');
    return $user instanceof UserInterface ? Url::fromRoute('view.bb_api_keys.page', ['user' => $user->id()]) : NULL;
  }

  /**
   * How to connect an agent or the CLI with the new key.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function connectElement(string $client_id): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:setup_paths',
      '#props' => [
        'selected' => 'ai',
        'filter_label' => (string) $this->t('Connect with'),
        'items' => [
          ['label' => (string) $this->t('AI'), 'value' => 'ai'],
          ['label' => (string) $this->t('CLI'), 'value' => 'cli'],
        ],
      ],
      '#slots' => [
        'panel_a' => [
          'caption' => $this->caption($this->t('Paste this into your agent:')),
          'prompt' => $this->copyItem("Connect the bakers.build CLI to this site with client ID {$client_id} using client credentials; the secret is in the environment variable BAKERS_CONSUMER_SECRET.", $this->t('Copy the agent prompt')),
        ],
        'panel_b' => [
          'caption' => $this->caption($this->t('Run this command, with the secret in BAKERS_CONSUMER_SECRET:')),
          'command' => $this->copyItem("bakers config init --scope connection --auth-type client_credentials --client-id {$client_id} --secret-env BAKERS_CONSUMER_SECRET", $this->t('Copy the config init command')),
        ],
      ],
      '#picker_region' => 'lines',
    ];
  }

}
