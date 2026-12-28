<?php

declare(strict_types=1);

namespace Drupal\bb_track\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\bb_track\AccountFees;
use Drupal\bb_track\Entity\Account;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The fee table of a billing account with a Release button per open fee.
 *
 * Every fee has its submit, also a released one that shows none: a page loaded
 * before the release then still gets the reason from AccountFees.
 */
final class AccountReleaseForm extends FormBase implements TrustedCallbackInterface {

  /**
   * Constructs the form.
   */
  public function __construct(protected AccountFees $fees) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('bb_track.account_fees'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_track_account_release';
  }

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['placeControls'];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\bb_track\Entity\Account|null $account
   *   The account.
   * @param array<string, mixed> $table
   *   The fee table; a `rendered` status cell takes the row's button.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?Account $account = NULL, array $table = []): array {
    assert($account instanceof Account);
    $form_state->set('account', $account);
    $form['#attributes']['data-hx-boost'] = 'false';
    $form['#cache']['max-age'] = 0;
    $form['controls'] = [];
    foreach ($this->fees->fees($account) as $key => $fee) {
      $label = $key === 'single' ? $this->t('Project fee') : $fee['label'];
      $form['controls'][$key] = [
        '#type' => 'submit',
        '#name' => 'release:' . $key,
        '#parents' => ['release:' . $key],
        '#value' => $this->t('Release'),
        '#bb_fee' => $key,
        // The attribute escapes it; t() would have done so before.
        '#attributes' => ['aria-label' => $this->t('Release') . ' ' . $label],
        '#theme_wrappers' => ['input__submit__bb_button'],
      ];
    }
    // Form API ignores a press while the form has no button at all.
    $form['controls']['none'] = [
      '#type' => 'submit',
      '#name' => 'none',
      '#value' => $this->t('Release'),
      '#bb_fee' => 'none',
    ];
    $form['table'] = $table;
    $form['#pre_render'][] = [self::class, 'placeControls'];
    return $form;
  }

  /**
   * Renders the buttons into their rows, after Form API processed them.
   *
   * @param array<string, mixed> $form
   *   The built form.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public static function placeControls(array $form): array {
    foreach ($form['table']['#props']['rows'] ?? [] as $key => $row) {
      if (($row['cells']['status']['kind'] ?? NULL) === 'rendered') {
        $form['table']['#props']['rows'][$key]['cells']['status']['markup'] = \Drupal::service('renderer')->render($form['controls'][$key]);
      }
    }
    // The component takes a list.
    $form['table']['#props']['rows'] = array_values($form['table']['#props']['rows'] ?? []);
    unset($form['controls']);
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $account = $form_state->get('account');
    assert($account instanceof Account);
    $pressed = $form_state->getTriggeringElement();
    // A fee gone since the page loaded matches no button, and Form API then
    // takes the first one: another fee's.
    if (!array_key_exists($pressed['#name'], $form_state->getUserInput())) {
      $this->messenger()->addError($this->t('This billing account changed elsewhere. Reload the page and try again.'));
      return;
    }
    try {
      $this->fees->release($account, $pressed['#bb_fee']);
      $this->messenger()->addStatus($this->t('Fee released.'));
    }
    catch (\InvalidArgumentException | \DomainException $error) {
      $this->messenger()->addError($error->getMessage());
    }
    // A busy account lock, or a database error: logged, never shown raw.
    catch (\Throwable $error) {
      $this->logger('bb_track')->error('Fee release failed: @message', ['@message' => $error->getMessage()]);
      $this->messenger()->addError($this->t('The fee could not be released. Refresh and retry.'));
    }
  }

}
