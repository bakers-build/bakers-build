<?php

declare(strict_types=1);

namespace Drupal\bb_track\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Form\DeleteDialogFormTrait;
use Drupal\bb_track\BillingSheets;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\LockContention;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirms Bill (with the external reference) or Void of a billing sheet.
 */
final class BillingSheetActionForm extends ConfirmFormBase {

  use DeleteDialogFormTrait;

  /**
   * Constructs the form.
   *
   * Injected services are protected and not readonly: a POST caches this form,
   * and DependencySerializationTrait restores only those properties.
   */
  public function __construct(
    protected BillingSheets $sheets,
    protected AccountInterface $currentUserProxy,
  ) {}

  /**
   * The action of the built form, `bill` or `void`.
   */
  protected string $action = 'bill';

  /**
   * Where Cancel returns to: the sheet.
   */
  protected ?Url $cancel = NULL;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('bb_track.billing_sheets'), $container->get('current_user'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_track_billing_sheet_action_form';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->action === 'bill' ? $this->t('Bill this billing sheet?') : $this->t('Void this billing sheet?');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    return $this->cancel ?? $this->returnUrl();
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Form state.
   * @param \Drupal\bb_core\Entity\BbWorkspaceInterface|null $bb_workspace
   *   The route's workspace; the sheet must belong to it.
   * @param \Drupal\bb_track\Entity\BillingSheet|null $bb_track_billing_sheet
   *   The sheet.
   * @param string $action
   *   Either `bill` or `void`.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?BbWorkspaceInterface $bb_workspace = NULL, ?BillingSheet $bb_track_billing_sheet = NULL, string $action = 'bill'): array {
    if (!$bb_workspace instanceof BbWorkspaceInterface || !$bb_track_billing_sheet instanceof BillingSheet
      || (int) $bb_track_billing_sheet->get('workspace_id')->target_id !== (int) $bb_workspace->id()) {
      throw new NotFoundHttpException('No such billing sheet in this workspace.');
    }
    $form_state->set('sheet', (int) $bb_track_billing_sheet->id());
    $this->action = $action;
    $this->cancel = $bb_track_billing_sheet->toUrl('canonical');
    $state = $bb_track_billing_sheet->get('state')->value;
    $form = parent::buildForm($form, $form_state);
    $form['#attributes']['data-hx-boost'] = 'false';
    $form['#attributes']['autocomplete'] = 'off';
    $form['messages'] = ['#type' => 'status_messages', '#weight' => -1000];
    if ($action === 'bill') {
      $form['reference'] = [
        '#type' => 'textfield',
        '#title' => $this->t('External reference'),
        '#description' => $this->t('The number the invoice carries elsewhere.'),
        '#maxlength' => 255,
        '#required' => TRUE,
      ];
    }
    $form['actions']['submit']['#value'] = $action === 'bill' ? $this->t('Bill') : $this->t('Void');
    // Bill only a draft; a voided sheet has nothing left to do.
    $form['actions']['submit']['#access'] = $action === 'bill' ? $state === 'draft' : $state !== 'voided';
    $this->attachDeleteDialog($form);
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $sheet = BillingSheet::load($form_state->get('sheet'));
    $workspace = $sheet?->get('workspace_id')->entity;
    if (!$sheet instanceof BillingSheet || !$workspace instanceof BbWorkspaceInterface || !$this->sheets->mayManage($this->currentUserProxy, $workspace)) {
      $this->messenger()->addError($this->t('Billing sheet not found.'));
      $form_state->setRebuild();
      return;
    }
    try {
      $args = ['@number' => $sheet->get('number')->value];
      if ($this->action === 'bill') {
        $this->sheets->bill($sheet, trim((string) $form_state->getValue('reference')));
        $this->messenger()->addStatus($this->t('Billing sheet @number is billed.', $args));
        $form_state->setRedirectUrl($sheet->toUrl('canonical'));
        return;
      }
      $this->sheets->void($sheet);
      $this->messenger()->addStatus($this->t('Billing sheet @number is void.', $args));
    }
    catch (\InvalidArgumentException | \DomainException | LockContention $error) {
      $this->messenger()->addError($error->getMessage());
      $form_state->setRebuild();
      return;
    }
    $form_state->setRedirectUrl($sheet->toUrl('canonical'));
  }

}
