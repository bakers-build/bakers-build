<?php

declare(strict_types=1);

namespace Drupal\bb_track\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbWorkspace;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Form\DeleteDialogFormTrait;
use Drupal\bb_track\AccountValidation;
use Drupal\bb_track\BillingSheets;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\LockContention;
use Drupal\bb_track\Statistics\Budgets;
use Drupal\bb_track\Statistics\BudgetsTable;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirms period and due fees of a new billing sheet and opens the draft.
 */
final class BillingSheetCreateForm extends ConfirmFormBase {

  use DeleteDialogFormTrait;

  /**
   * Constructs the form.
   *
   * Injected services are protected and not readonly: a POST caches this form,
   * and DependencySerializationTrait restores only those properties.
   */
  public function __construct(
    protected BillingSheets $sheets,
    protected Budgets $budgets,
    protected AccountInterface $currentUserProxy,
  ) {}

  /**
   * The account's name.
   */
  protected string $name = '';

  /**
   * Where Cancel returns to: the Budgets tab.
   */
  protected ?Url $cancel = NULL;

  /**
   * Whether anything can go on a new sheet.
   */
  protected bool $open = TRUE;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('bb_track.billing_sheets'),
      $container->get('bb_track.budgets'),
      $container->get('current_user'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_track_billing_sheet_create_form';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Create a billing sheet for @name', ['@name' => $this->name]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->open
      ? $this->t('The draft takes all open time of the period. You can change it until it is billed.')
      : $this->t('Nothing of this billing account can go on a new billing sheet.');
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
   *   The route's workspace; the account must belong to it.
   * @param \Drupal\bb_track\Entity\Account|null $bb_track_account
   *   The account.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?BbWorkspaceInterface $bb_workspace = NULL, ?Account $bb_track_account = NULL): array {
    if ($bb_workspace === NULL || $bb_track_account === NULL || !$this->budgets->includes($bb_workspace, $bb_track_account)) {
      throw new NotFoundHttpException('No such billing account in this workspace.');
    }
    $form_state->set('workspace', (int) $bb_workspace->id())->set('account', (int) $bb_track_account->id());
    $proposal = $this->sheets->proposal($bb_track_account);
    // A submitted form stays whole when its last fee or time is just taken,
    // so that the submit is refused with the reason.
    $this->open = $proposal !== NULL || ($form_state->getUserInput() !== [] && !$form_state->isRebuilding());
    $this->name = (string) $bb_track_account->label();
    $this->cancel = Url::fromRoute('bb_track.workspace.insights_budgets', ['bb_workspace' => $bb_workspace->get('slug')->value]);
    $form = parent::buildForm($form, $form_state);
    $form['#attributes']['data-hx-boost'] = 'false';
    $form['#attributes']['autocomplete'] = 'off';
    if ($this->open) {
      $form += $this->fields($proposal ?? ['from' => '', 'to' => '', 'fees' => []], AccountValidation::feeKind($bb_track_account));
    }
    $form['actions']['submit']['#value'] = $this->t('Create sheet');
    $form['actions']['submit']['#access'] = $this->open;
    $this->attachDeleteDialog($form);
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $account = Account::load($form_state->get('account'));
    $workspace = BbWorkspace::load($form_state->get('workspace'));
    if (!$account instanceof Account || !$workspace instanceof BbWorkspaceInterface
      || !$this->sheets->mayManage($this->currentUserProxy, $workspace) || !$this->budgets->includes($workspace, $account)) {
      $this->refuse($form_state, (string) $this->t('Billing account not found.'));
      return;
    }
    $fees = array_values(array_filter((array) $form_state->getValue('fees'), static fn (mixed $key): bool => is_string($key) && $key !== ''));
    if ($fees === [] && AccountValidation::feeKind($account) !== NULL) {
      $this->refuse($form_state, (string) $this->t('Choose at least one fee: only a sheet with a fee can be billed.'));
      return;
    }
    try {
      $sheet = $this->sheets->create($account, (string) $form_state->getValue('from'), (string) $form_state->getValue('to'), NULL, NULL, $fees);
    }
    catch (\InvalidArgumentException | \DomainException | LockContention $error) {
      $this->refuse($form_state, $error->getMessage());
      return;
    }
    $this->messenger()->addStatus($this->t('Billing sheet @number is created as a draft.', ['@number' => $sheet->get('number')->value]));
    $form_state->setRedirectUrl($sheet->toUrl('canonical'));
  }

  /**
   * Period and, for a fixed fee, the due fees.
   *
   * @param array{from: string, to: string, fees: array<string, array<string, mixed>>} $proposal
   *   What BillingSheets::proposal() returned.
   * @param string|null $kind
   *   The account's fee kind.
   *
   * @return array<string, mixed>
   *   The form elements.
   */
  private function fields(array $proposal, ?string $kind): array {
    $fields = [
      'from' => [
        '#type' => 'date',
        '#title' => $this->t('From'),
        '#default_value' => $proposal['from'],
        '#required' => TRUE,
      ],
      'to' => [
        '#type' => 'date',
        '#title' => $this->t('To'),
        '#default_value' => $proposal['to'],
        '#required' => TRUE,
      ],
    ];
    if ($kind !== NULL) {
      $fields['fees'] = [
        '#type' => 'checkboxes',
        '#title' => $this->t('Fees'),
        '#options' => array_map(static function (array $fee): string {
          $money = BudgetsTable::money($fee['amount']);
          return $fee['label'] . ' · ' . ($money['exact'] ?? $money['value']);
        }, $proposal['fees']),
        '#default_value' => array_keys($proposal['fees']),
        // BillingSheets checks the keys and names what is wrong; the list
        // here no longer holds a fee another sheet took meanwhile.
        '#validated' => TRUE,
      ];
    }
    return $fields;
  }

  /**
   * Shows the reason and the form again.
   */
  private function refuse(FormStateInterface $form_state, string $reason): void {
    $this->messenger()->addError($reason);
    $form_state->setRebuild();
  }

}
