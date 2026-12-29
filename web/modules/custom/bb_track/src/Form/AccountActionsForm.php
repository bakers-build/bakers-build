<?php

declare(strict_types=1);

namespace Drupal\bb_track\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\WorkAssignments;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Make default and Archive in the header of a billing account's page.
 *
 * The default and ticket links exclude each other: the default offers no
 * Archive, a linked account no Make default, an archived account neither. Both
 * submits always exist, also unprinted: a page loaded before a change then
 * still gets the reason from the domain.
 */
final class AccountActionsForm extends FormBase {

  /**
   * Constructs the form.
   */
  public function __construct(protected WorkAssignments $assignments) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('bb_track.assignments'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_track_account_actions';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?Account $account = NULL): array {
    assert($account instanceof Account);
    $form_state->set('account', $account);
    $form['#attributes']['data-hx-boost'] = 'false';
    $form['#cache']['max-age'] = 0;
    $offered = $account->get('active')->value && !$account->get('is_default')->value;
    $form['make_default'] = [
      '#type' => 'submit',
      '#name' => 'make_default',
      '#value' => $this->t('Make default'),
      '#submit' => ['::makeDefault'],
      '#printed' => !$offered || WorkAssignments::linkedTickets($account) !== [],
    ];
    $form['archive'] = [
      '#type' => 'submit',
      '#name' => 'archive',
      '#value' => $this->t('Archive'),
      '#submit' => ['::archive'],
      '#printed' => !$offered,
    ];
    foreach (['make_default', 'archive'] as $action) {
      $form[$action] += ['#bb_variant' => 'ghost', '#theme_wrappers' => ['input__submit__bb_button']];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Unreachable: both submits declare their own #submit callback.
  }

  /**
   * Makes the account the project default.
   *
   * @SuppressWarnings("PHPMD.UnusedFormalParameter")
   */
  public function makeDefault(array &$form, FormStateInterface $form_state): void {
    $account = $this->account($form_state);
    $this->persist(
      fn () => $this->assignments->makeDefault((int) $account->get('project_id')->target_id, (int) $account->id()),
      $this->t('Default billing account changed. Existing bookings keep their account.'),
    );
  }

  /**
   * Archives the account; old bookings keep their id.
   *
   * @SuppressWarnings("PHPMD.UnusedFormalParameter")
   */
  public function archive(array &$form, FormStateInterface $form_state): void {
    $account = $this->account($form_state);
    if (!$account->get('active')->value) {
      $this->messenger()->addError($this->t('This billing account changed elsewhere. Reload the page and try again.'));
      return;
    }
    $this->persist(
      fn () => $this->assignments->saveAccount((int) $account->get('project_id')->target_id, [
        'name' => (string) $account->label(),
        'external_id' => (string) $account->get('external_id')->value,
        'active' => FALSE,
      ], (int) $account->id()),
      $this->t('Billing account archived. Existing bookings keep their account; its tickets use the inherited account.'),
    );
  }

  /**
   * The page's account.
   */
  private function account(FormStateInterface $form_state): Account {
    $account = $form_state->get('account');
    assert($account instanceof Account);
    return $account;
  }

  /**
   * Runs a billing-account write, mapping its domain errors to a message.
   */
  private function persist(callable $write, TranslatableMarkup $success): void {
    try {
      $write();
      $this->messenger()->addStatus($success);
    }
    catch (\InvalidArgumentException | \DomainException $error) {
      $this->messenger()->addError($error->getMessage());
    }
    catch (\Throwable $error) {
      $this->logger('bb_track')->error('Billing account write failed: @message', ['@message' => $error->getMessage()]);
      $this->messenger()->addError($this->t('The billing account could not be saved. Refresh and retry.'));
    }
  }

}
