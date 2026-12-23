<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\bb_core\Access\VpnSharing;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shares one private network between workspaces, agreed by an admin of each.
 *
 * The owner's admin creates a code for one workspace; that workspace's admin
 * enters it, sees whose network it is and confirms. Either side detaches
 * alone. The code exists only in the `no-store` response to its creating POST
 * (ApiKeyNoStoreSubscriber).
 */
final class VpnSharingForm extends VpnFormBase {

  /**
   * Who shares a network with whom.
   */
  protected VpnSharing $sharing;

  /**
   * Loads the service accounts and the workspace to detach.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->sharing = $container->get(VpnSharing::class);
    $form->entityTypeManager = $container->get('entity_type.manager');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_vpn_sharing_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?BbWorkspaceInterface $bb_workspace = NULL): array {
    assert($bb_workspace instanceof BbWorkspaceInterface);
    $form['#cache']['max-age'] = 0;
    $form['#theme'] = 'bb_create_dialog';
    $form_state->set('workspace', $bb_workspace);
    // The state this form was opened on: a repeated POST finds another one.
    $form['seen'] = ['#type' => 'hidden', '#default_value' => $this->fingerprint($bb_workspace)];
    $form['actions'] = [
      '#type' => 'actions',
      'cancel' => $this->closeButton('ghost', (string) $this->t('Cancel')) + ['#weight' => -10],
    ];
    $attached = $this->sharing->attached($bb_workspace);
    $form = match (TRUE) {
      is_string($form_state->get('code')) => $this->buildCode($form, $form_state->get('code')),
      !$bb_workspace->get('vpn_network')->isEmpty() => $this->buildAttached($form, $bb_workspace),
      $attached !== [] || !$bb_workspace->get('vpn_login_server')->isEmpty() => $this->buildOwner($form, $bb_workspace, $attached),
      default => $this->buildJoin($form, $form_state),
    };
    $this->attachDialogHtmx($form);
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->getValue('seen') !== $this->fingerprint($this->workspace($form_state))) {
      $form_state->setErrorByName('', $this->t('The shared network has changed since this form was opened. Close it and open it again.'));
    }
  }

  /**
   * Checks the code, and at the confirmation the network it was shown for.
   *
   * @param array $form
   *   The form; ungenerified, because validateForm() takes it by reference.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateCode(array &$form, FormStateInterface $form_state): void {
    $this->validateForm($form, $form_state);
    try {
      $owner = $this->sharing->inviter($this->workspace($form_state), trim((string) $form_state->getValue('code')));
    }
    catch (\DomainException) {
      $form_state->setErrorByName('code', $this->t('This code does not work for this workspace. A code works once, for 24 hours. Ask the other admin for a new one.'));
      return;
    }
    $shown = $form_state->getValue('owner');
    if ($shown !== NULL && $shown !== $owner->uuid()) {
      $form_state->setErrorByName('code', $this->t('This code belongs to another network than the one shown. Enter it again.'));
    }
    $form_state->set('inviter', $owner);
  }

  /**
   * Asks to confirm the network the entered code belongs to.
   *
   * @param array<string, mixed> $form
   *   The form; unused.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @SuppressWarnings("PHPMD.UnusedFormalParameter")
   */
  public function askConfirmation(array &$form, FormStateInterface $form_state): void {
    $owner = $form_state->get('inviter');
    assert($owner instanceof BbWorkspaceInterface);
    $form_state->set('owner', $owner->uuid());
    // A POST rebuild is cached by default, which would store the code.
    $form_state->disableCache();
    $form_state->setRebuild();
  }

  /**
   * Attaches this workspace to the confirmed network.
   *
   * @param array<string, mixed> $form
   *   The form; unused.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @SuppressWarnings("PHPMD.UnusedFormalParameter")
   */
  public function attach(array &$form, FormStateInterface $form_state): void {
    $this->sharing->attach($this->workspace($form_state), trim((string) $form_state->getValue('code')));
    $owner = $form_state->get('inviter');
    assert($owner instanceof BbWorkspaceInterface);
    $this->messenger()->addStatus($this->t('This workspace now uses the private network of @name.', ['@name' => $owner->label()]));
    $this->respondAtReturnUrl($form_state);
  }

  /**
   * Creates an invitation code.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @SuppressWarnings("PHPMD.UnusedFormalParameter")
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $workspace = $this->workspace($form_state);
    // Syncing keeps `changed`, so the settings below the dialog still save.
    $workspace->set('vpn_sync_account', $form_state->getValue('sync_account'))->setSyncing(TRUE)->save();
    $form_state->set('code', $this->sharing->invite($workspace, strtolower(trim((string) $form_state->getValue('handle')))));
    $form_state->disableCache();
    $form_state->setRebuild();
  }

  /**
   * Changes the account whose sync serves the network.
   *
   * @param array<string, mixed> $form
   *   The form; unused.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @SuppressWarnings("PHPMD.UnusedFormalParameter")
   */
  public function saveSyncAccount(array &$form, FormStateInterface $form_state): void {
    $this->workspace($form_state)->set('vpn_sync_account', $form_state->getValue('sync_account'))->save();
    $this->messenger()->addStatus($this->t('Sync account saved.'));
    $this->respondAtReturnUrl($form_state);
  }

  /**
   * Detaches the workspace the pressed button names.
   *
   * @param array<string, mixed> $form
   *   The form; unused.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @SuppressWarnings("PHPMD.UnusedFormalParameter")
   */
  public function detach(array &$form, FormStateInterface $form_state): void {
    $workspace = $this->entityTypeManager->getStorage('bb_workspace')->load($form_state->getTriggeringElement()['#workspace_id'] ?? 0);
    if ($workspace instanceof BbWorkspaceInterface) {
      $this->sharing->detach($workspace);
      $this->messenger()->addStatus($this->t('@name is detached from the private network.', ['@name' => $workspace->label()]));
    }
    $this->respondAtReturnUrl($form_state);
  }

  /**
   * The new code, rendered in place of the question.
   *
   * @param array<string, mixed> $form
   *   The form to fill.
   * @param string $code
   *   The code, present only in this response.
   *
   * @return array<string, mixed>
   *   The form.
   */
  private function buildCode(array $form, string $code): array {
    $this->replaceHull($form);
    $form['warning'] = $this->note('attention', (string) $this->t('This code is shown once. Give it to an admin of the other workspace. It works once, for 24 hours, and only for the workspace whose handle you entered; if that handle does not exist, it works for none.'));
    $form += $this->copyItem('invitation', (string) $this->t('Invitation code'), (string) $this->t('Copy the invitation code'), $code);
    $form['actions'] = ['#type' => 'actions', 'done' => $this->closeButton('primary', (string) $this->t('Done'))];
    return $form;
  }

  /**
   * An attached workspace: whose network it uses, and the way out.
   *
   * @param array<string, mixed> $form
   *   The form to fill.
   * @param \Drupal\bb_core\Entity\BbWorkspaceInterface $workspace
   *   The attached workspace.
   *
   * @return array<string, mixed>
   *   The form.
   */
  private function buildAttached(array $form, BbWorkspaceInterface $workspace): array {
    $form['about'] = $this->note('attention', (string) $this->t('This workspace uses the private network of @name. After you detach, its machines are closed, and its members lose their devices unless they are in another workspace of that network.', ['@name' => $this->sharing->owner($workspace)->label()]));
    $form['actions']['detach'] = $this->detachButton($workspace);
    return $form;
  }

  /**
   * The network's owner: who is attached, the sync account and a new code.
   *
   * @param array<string, mixed> $form
   *   The form to fill.
   * @param \Drupal\bb_core\Entity\BbWorkspaceInterface $workspace
   *   The owner.
   * @param array<int, \Drupal\bb_core\Entity\BbWorkspaceInterface> $attached
   *   The attached workspaces by id.
   *
   * @return array<string, mixed>
   *   The form.
   */
  private function buildOwner(array $form, BbWorkspaceInterface $workspace, array $attached): array {
    foreach ($attached as $id => $other) {
      $form["attached_$id"] = $this->note('neutral', (string) $this->t('@name is attached. After you detach it, its machines are closed, and its members lose their devices unless they are in another workspace of this network.', ['@name' => $other->label()]));
      $form["detach_$id"] = $this->detachButton($other) + [
        '#name' => "detach_$id",
        '#attributes' => ['aria-label' => $this->t('Detach @name', ['@name' => $other->label()])],
        '#picker_region' => 'lines',
      ];
    }
    if ($workspace->get('vpn_login_server')->isEmpty()) {
      return $form;
    }
    $accounts = $this->serviceAccounts($workspace);
    if ($accounts === []) {
      $form['about'] = $this->note('attention', (string) $this->t('Create a service account in this workspace first and run the sync as it. A shared network answers no other account.'));
      return $form;
    }
    $form['about'] = $this->note('attention', (string) $this->t('Members of an attached workspace sign in to your network, and your Headscale stores their names and email addresses. A machine ID that both workspaces use closes both machines.'));
    $current = (string) $workspace->get('vpn_sync_account')->target_id;
    $form['sync_account'] = [
      '#type' => 'select',
      '#title' => $this->t('Sync account'),
      '#options' => $accounts,
      '#empty_option' => $this->t('- Select -'),
      '#default_value' => isset($accounts[$current]) ? $current : NULL,
      '#description' => $this->t('The service account your sync runs as. While a workspace is attached, only this account gets the access data.'),
      '#required' => TRUE,
      '#picker_region' => 'lines',
    ];
    $form['handle'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Workspace handle'),
      '#description' => $this->t("The first part of the other workspace's address, for example acme in /acme/tickets."),
      '#maxlength' => 64,
      '#required' => TRUE,
      '#picker_region' => 'lines',
    ];
    $form['actions']['submit'] = $this->submitButton((string) $this->t('Create code'));
    if ($attached !== []) {
      $form['actions']['save'] = [
        '#submit' => ['::saveSyncAccount'],
        '#limit_validation_errors' => [['sync_account'], ['seen'], ['']],
        '#weight' => -5,
      ] + $this->submitButton((string) $this->t('Save sync account'));
    }
    return $form;
  }

  /**
   * A workspace without a network: the code, then the confirmation.
   *
   * @param array<string, mixed> $form
   *   The form to fill.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  private function buildJoin(array $form, FormStateInterface $form_state): array {
    $owner = $form_state->get('inviter');
    // The confirming POST names the network it was shown.
    if (!$owner instanceof BbWorkspaceInterface && !is_string($form_state->getUserInput()['owner'] ?? NULL)) {
      $form['about'] = $this->note('neutral', (string) $this->t('Members and machines of this workspace then use the private network of another one. An admin there creates a code for this workspace.'));
      $form['code'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Invitation code'),
        '#required' => TRUE,
        '#attributes' => ['autocomplete' => 'off'],
        '#picker_region' => 'lines',
      ];
      $form['actions']['submit'] = [
        '#validate' => ['::validateCode'],
        '#submit' => ['::askConfirmation'],
      ] + $this->submitButton((string) $this->t('Continue'));
      return $form;
    }
    $this->replaceHull($form);
    $form['code'] = ['#type' => 'hidden', '#default_value' => ''];
    $form['owner'] = ['#type' => 'hidden', '#default_value' => $form_state->get('owner')];
    if ($owner instanceof BbWorkspaceInterface) {
      $form['about'] = $this->note('attention', (string) $this->t('Attach this workspace to the private network of @name? Its members can then sign in there, and the Headscale of @name stores their names and email addresses. All its machines that may join a private network join that one. A machine ID that both workspaces use closes both machines.', ['@name' => $owner->label()]));
    }
    $form['actions']['submit'] = [
      '#validate' => ['::validateCode'],
      '#submit' => ['::attach'],
    ] + $this->submitButton((string) $this->t('Attach'));
    return $form;
  }

  /**
   * A submit button of the dialog.
   *
   * @return array<string, mixed>
   *   The element.
   */
  private function submitButton(string $label): array {
    return ['#type' => 'submit', '#value' => $label, '#theme_wrappers' => ['input__submit__bb_button']];
  }

  /**
   * The button that detaches one workspace, whatever else the form holds.
   *
   * @return array<string, mixed>
   *   The element.
   */
  private function detachButton(BbWorkspaceInterface $workspace): array {
    return [
      '#submit' => ['::detach'],
      '#limit_validation_errors' => [['seen'], ['']],
      '#workspace_id' => $workspace->id(),
    ] + $this->submitButton((string) $this->t('Detach'));
  }

  /**
   * The active service accounts of a workspace.
   *
   * @return array<int|string, string>
   *   The names by user id.
   */
  private function serviceAccounts(BbWorkspaceInterface $workspace): array {
    $names = [];
    $accounts = $this->entityTypeManager->getStorage('user')->loadByProperties([
      ServiceAccountManager::MARKER_FIELD => $workspace->id(),
      'status' => 1,
    ]);
    foreach ($accounts as $id => $account) {
      if ($account instanceof UserInterface) {
        $names[$id] = $account->getAccountName();
      }
    }
    return $names;
  }

  /**
   * Identifies who shares the network now.
   */
  private function fingerprint(BbWorkspaceInterface $workspace): string {
    return hash('sha256', (string) json_encode([
      $workspace->get('vpn_network')->target_id,
      $workspace->get('vpn_login_server')->value,
      array_keys($this->sharing->attached($workspace)),
    ]));
  }

}
