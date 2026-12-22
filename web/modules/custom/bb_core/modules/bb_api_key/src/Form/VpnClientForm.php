<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Template\Attribute;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Install\VpnConsumer;
use Drupal\bb_core\Plugin\UiPatterns\Source\CreateActionSource;
use Drupal\island\Form\WrappedDialogFormBase;

/**
 * Creates, replaces or revokes the sign-in client of a workspace's Headscale.
 *
 * Opened over the workspace settings, and a full page without JavaScript. The
 * secret exists only in the response to the creating POST, which is `no-store`
 * (ApiKeyNoStoreSubscriber) and never reaches the form cache.
 */
final class VpnClientForm extends WrappedDialogFormBase {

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

    $login_server = (string) $bb_workspace->get('vpn_login_server')->value;
    $exists = VpnConsumer::ofWorkspace($bb_workspace) !== NULL;
    // The client this form was opened on: a repeated POST finds another one.
    $form['seen'] = ['#type' => 'hidden', '#default_value' => $this->fingerprint($bb_workspace)];
    $form['about'] = $this->note($exists ? 'attention' : 'neutral', (string) match (TRUE) {
      $login_server === '' => $this->t('Save a VPN login server in the workspace settings first.'),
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
   * {@inheritdoc}
   */
  protected function returnUrl(): Url {
    $url = parent::returnUrl();
    $workspace = $this->getRequest()->attributes->get('bb_workspace');
    if ($url->isRouted() && $url->getRouteName() === '<front>' && $workspace instanceof BbWorkspaceInterface) {
      return Url::fromRoute('bb_core.bb_workspace.settings', ['bb_workspace' => $workspace->getSlug()]);
    }
    return $url;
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
    if ($this->isDialogRequest()) {
      // The whole hull is swapped, so Done replaces the submit buttons.
      $form['#attached']['http_header'][] = ['HX-Retarget', '#' . CreateActionSource::TARGET_ID, TRUE];
      $form['#attached']['http_header'][] = ['HX-Reselect', 'dialog:not(dialog dialog)', TRUE];
      $form['#attached']['http_header'][] = ['HX-Reswap', 'innerHTML', TRUE];
    }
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
   * A note above the actions.
   *
   * @return array<string, mixed>
   *   The component.
   */
  private function note(string $tone, string $text): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:note',
      '#props' => ['tone' => $tone],
      '#slots' => ['body' => $text],
      '#picker_region' => 'lines',
    ];
  }

  /**
   * A captioned value with a copy button.
   *
   * @return array<string, array<string, mixed>>
   *   The caption and the copy item.
   */
  private function copyItem(string $key, string $caption, string $label, string $value): array {
    return [
      $key . '_label' => [
        '#type' => 'component',
        '#component' => 'bb_theme:text',
        '#props' => ['text' => $caption, 'size' => 'meta', 'tone' => 'light'],
        '#picker_region' => 'lines',
      ],
      $key => [
        '#type' => 'component',
        '#component' => 'bb_theme:setup_command',
        '#props' => ['command' => $value, 'label' => $label],
        '#picker_region' => 'lines',
      ],
    ];
  }

  /**
   * A button that closes the dialog, or leaves the page without JavaScript.
   *
   * @return array<string, mixed>
   *   The component.
   */
  private function closeButton(string $variant, string $label): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:button',
      '#props' => [
        'variant' => $variant,
        'label' => $label,
        'href' => $this->returnUrl()->toString(),
        'attributes' => new Attribute(['data-dialog-cancel' => 'data-dialog-cancel']),
      ],
    ];
  }

  /**
   * Identifies the client's current secret without revealing it.
   */
  private function fingerprint(BbWorkspaceInterface $workspace): string {
    $client = VpnConsumer::ofWorkspace($workspace);
    return $client === NULL ? 'none' : hash('sha256', (string) $client->get('secret')->value);
  }

  /**
   * The workspace the form was opened for.
   */
  private function workspace(FormStateInterface $form_state): BbWorkspaceInterface {
    $workspace = $form_state->get('workspace');
    assert($workspace instanceof BbWorkspaceInterface);
    return $workspace;
  }

}
