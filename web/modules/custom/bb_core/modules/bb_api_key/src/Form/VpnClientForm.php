<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Install\VpnConsumer;

/**
 * Creates, replaces or revokes the sign-in client of a workspace's Headscale.
 *
 * Opened over the workspace settings, and a full page without JavaScript. The
 * secret exists only in the response to the creating POST, which is `no-store`
 * (ApiKeyNoStoreSubscriber) and never reaches the form cache.
 */
final class VpnClientForm extends VpnFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_vpn_client_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?BbWorkspaceInterface $bb_workspace = NULL): array {
    assert($bb_workspace instanceof BbWorkspaceInterface);
    $form['#cache']['max-age'] = 0;
    $form['#theme'] = 'bb_create_dialog';
    $form_state->set('workspace', $bb_workspace);

    $secret = $form_state->get('secret');
    if (is_string($secret)) {
      $form = $this->buildResult($form, $bb_workspace, $secret);
      $this->attachDialogHtmx($form);
      return $form;
    }

    // An attached workspace's members sign in through its network's owner.
    $login_server = $bb_workspace->get('vpn_network')->isEmpty() ? (string) $bb_workspace->get('vpn_login_server')->value : '';
    $exists = VpnConsumer::ofWorkspace($bb_workspace) !== NULL;
    // The client this form was opened on: a repeated POST finds another one.
    $form['seen'] = ['#type' => 'hidden', '#default_value' => $this->fingerprint($bb_workspace)];
    $form['about'] = $this->note($exists ? 'attention' : 'neutral', (string) match (TRUE) {
      $login_server === '' => $this->t('Save a VPN login server of this workspace in its settings first.'),
      $exists => $this->t('Members sign in to @server with their bakers.build account. After you replace the secret, nobody can sign in until the new one is in the Headscale config. Devices already signed in stay connected.', ['@server' => $login_server]),
      default => $this->t('Lets the members of this workspace sign in to @server with their bakers.build account.', ['@server' => $login_server]),
    });
    $form['actions'] = [
      '#type' => 'actions',
      'cancel' => $this->closeButton('ghost', (string) $this->t('Cancel')) + ['#weight' => -10],
      'submit' => [
        '#type' => 'submit',
        '#value' => $exists ? $this->t('Replace secret') : $this->t('Create sign-in client'),
        '#theme_wrappers' => ['input__submit__bb_button'],
        '#access' => $login_server !== '',
      ],
      'revoke' => [
        '#type' => 'submit',
        '#value' => $this->t('Revoke'),
        '#submit' => ['::revoke'],
        '#theme_wrappers' => ['input__submit__bb_button'],
        '#access' => $exists,
        '#weight' => -5,
      ],
    ];
    $this->attachDialogHtmx($form);
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->getValue('seen') !== $this->fingerprint($this->workspace($form_state))) {
      $form_state->setErrorByName('', $this->t('The sign-in client has changed since this form was opened. Close it and open it again.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $form_state->set('secret', VpnConsumer::issue($this->workspace($form_state)));
    // A POST rebuild is cached by default, which would store the secret.
    $form_state->disableCache();
    $form_state->setRebuild();
  }

  /**
   * Ends the sign-in for everyone.
   *
   * @param array<string, mixed> $form
   *   The form; unused.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @SuppressWarnings("PHPMD.UnusedFormalParameter")
   */
  public function revoke(array &$form, FormStateInterface $form_state): void {
    VpnConsumer::revoke($this->workspace($form_state));
    $this->messenger()->addStatus($this->t('VPN sign-in client revoked.'));
    $this->respondAtReturnUrl($form_state);
  }

  /**
   * The client ID and its secret, rendered in place of the question.
   *
   * @param array<string, mixed> $form
   *   The form to fill.
   * @param \Drupal\bb_core\Entity\BbWorkspaceInterface $workspace
   *   The workspace.
   * @param string $secret
   *   The plaintext secret, present only in this response.
   *
   * @return array<string, mixed>
   *   The result form.
   */
  private function buildResult(array $form, BbWorkspaceInterface $workspace, string $secret): array {
    $this->replaceHull($form);
    $form['warning'] = $this->note('attention', (string) $this->t('This secret is shown once. Put both values into the oidc section of your Headscale config now. If you lose the secret, replace it here.'));
    $form += $this->copyItem('client_id', (string) $this->t('Client ID'), (string) $this->t('Copy the client ID'), (string) VpnConsumer::ofWorkspace($workspace)?->get('client_id')->value);
    $form += $this->copyItem('secret', (string) $this->t('Secret'), (string) $this->t('Copy the secret'), $secret);
    $form['actions'] = [
      '#type' => 'actions',
      'done' => $this->closeButton('primary', (string) $this->t('Done')),
    ];
    return $form;
  }

  /**
   * Identifies the client's current secret without revealing it.
   */
  private function fingerprint(BbWorkspaceInterface $workspace): string {
    $client = VpnConsumer::ofWorkspace($workspace);
    return $client === NULL ? 'none' : hash('sha256', (string) $client->get('secret')->value);
  }

}
