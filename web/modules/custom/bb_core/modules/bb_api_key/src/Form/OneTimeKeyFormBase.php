<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Form;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Template\Attribute;
use Drupal\Core\Url;
use Drupal\bb_api_key\ApiKeyManager;
use Drupal\bb_core\Plugin\UiPatterns\Source\CreateActionSource;
use Drupal\island\Form\WrappedDialogFormBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Issues an API key and reveals its secret exactly once.
 *
 * Opened as a dialog, and still a full page at the same route without
 * JavaScript. Responses are `no-store` (ApiKeyNoStoreSubscriber). The secret
 * exists only in the response to the creating POST: the rebuilt result is
 * never written to the form cache, the session, tempstore, a log or a URL. A
 * session-bound, lock-consumed, expiring nonce posted with the form stops a
 * replayed POST (back navigation, duplicate submit) from creating a second
 * key.
 */
abstract class OneTimeKeyFormBase extends WrappedDialogFormBase {

  /**
   * How long an unconsumed submission nonce stays valid, in seconds.
   */
  private const int NONCE_TTL = 3600;

  /**
   * Supplies the default expiry and parses the posted date.
   */
  protected ApiKeyManager $apiKeyManager;

  /**
   * Holds valid-but-unconsumed submission nonces.
   */
  protected KeyValueExpirableFactoryInterface $keyValueExpirableFactory;

  /**
   * Serializes the consumption of one nonce.
   */
  protected LockBackendInterface $lock;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->apiKeyManager = $container->get('bb_api_key.manager');
    $form->keyValueExpirableFactory = $container->get('keyvalue.expirable');
    $form->lock = $container->get('lock');
    return $form;
  }

  /**
   * The key-value collection of this form's nonces, also their lock prefix.
   */
  abstract protected function nonceCollection(): string;

  /**
   * What a nonce is good for: the actor, and the target where there is one.
   *
   * @return int|array<string, int>
   *   The value stored with the nonce.
   */
  abstract protected function nonceBinding(FormStateInterface $form_state): int|array;

  /**
   * Issues the key, or reports the failure through the messenger.
   *
   * @return array<string, string>|null
   *   The `client_id`, the `secret` and what else the result shows, or NULL
   *   when nothing was issued.
   */
  abstract protected function issue(FormStateInterface $form_state): ?array;

  /**
   * Where to return when the opener sent no usable destination.
   */
  abstract protected function fallbackUrl(): ?Url;

  /**
   * The one-time result of the submission this form was rebuilt after.
   *
   * @return array<string, string>|null
   *   The result, or NULL before a key was issued.
   */
  protected function issued(FormStateInterface $form_state): ?array {
    return $form_state->get('result');
  }

  /**
   * The hidden nonce that travels with the POST.
   *
   * A fresh one is minted only for a fresh form, so a replayed submission
   * carries a consumed one.
   *
   * @return array<string, mixed>
   *   The form element.
   */
  protected function nonceElement(FormStateInterface $form_state): array {
    $nonce = $form_state->get('nonce');
    if (!is_string($nonce)) {
      $posted = $form_state->getUserInput()['nonce'] ?? NULL;
      $nonce = is_string($posted) && $posted !== '' ? $posted : $this->mintNonce($form_state);
      $form_state->set('nonce', $nonce);
    }
    return ['#type' => 'hidden', '#value' => $nonce];
  }

  /**
   * The expiry date field.
   *
   * @return array<string, mixed>
   *   The form element.
   */
  protected function expiresElement(TranslatableMarkup $description): array {
    return [
      '#type' => 'date',
      '#title' => $this->t('Expires'),
      '#description' => $description,
      '#default_value' => $this->apiKeyManager->defaultExpiryDate(),
      '#required' => TRUE,
      '#picker_region' => 'lines',
    ];
  }

  /**
   * The choice of a key without an end date, below an optional date field.
   *
   * @return array<string, mixed>
   *   The form element.
   */
  protected function neverExpiresElement(): array {
    return [
      '#type' => 'checkbox',
      '#title' => $this->t('Never expires'),
      '#description' => $this->t('The date above is then ignored. The key works until someone revokes it, also when it is stolen: use it only for a service whose host is well protected.'),
      '#default_value' => FALSE,
      '#picker_region' => 'lines',
    ];
  }

  /**
   * The posted expiry date, or NULL for a key that never expires.
   */
  protected function postedExpiry(FormStateInterface $form_state): ?string {
    return $form_state->getValue('never_expires') ? NULL : (string) $form_state->getValue('expires');
  }

  /**
   * The Cancel and submit row.
   *
   * @return array<string, mixed>
   *   The form element.
   */
  protected function actionsElement(TranslatableMarkup $submit): array {
    return [
      '#type' => 'actions',
      'cancel' => $this->returnButton('ghost', $this->t('Cancel')) + ['#weight' => -10],
      'submit' => [
        '#type' => 'submit',
        '#value' => $submit,
        '#theme_wrappers' => ['input__submit__bb_button'],
      ],
    ];
  }

  /**
   * A link to the return address that closes the dialog.
   *
   * @param string $variant
   *   The button variant.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The button label.
   * @param array<string, string> $attributes
   *   Further attributes.
   *
   * @return array<string, mixed>
   *   The button render array.
   */
  protected function returnButton(string $variant, TranslatableMarkup $label, array $attributes = []): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:button',
      '#props' => [
        'variant' => $variant,
        'label' => (string) $label,
        'href' => $this->returnUrl()->toString(),
        'attributes' => new Attribute(['data-dialog-cancel' => 'data-dialog-cancel'] + $attributes),
      ],
    ];
  }

  /**
   * Parses the posted expiry, or marks the date field.
   */
  protected function validateExpiry(FormStateInterface $form_state): void {
    try {
      $form_state->set('parsed_expires', $this->apiKeyManager->expiryTimestamp($this->postedExpiry($form_state)));
    }
    catch (\InvalidArgumentException $error) {
      $form_state->setErrorByName('expires', $error->getMessage());
    }
  }

  /**
   * Refuses a blank name.
   */
  protected function validateLabel(FormStateInterface $form_state): void {
    if (trim((string) $form_state->getValue('label')) === '') {
      $form_state->setErrorByName('label', $this->t('A name is required.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $binding = $this->nonceBinding($form_state);
    $nonce = (string) $form_state->getValue('nonce');
    $lock = $this->nonceCollection() . ':' . $nonce;
    if (!$this->lock->acquire($lock, 5)) {
      $this->messenger()->addError($this->t('That submission is still being processed. Try again.'));
      $form_state->setRebuild();
      return;
    }

    try {
      $stored = $this->nonceStore()->get($nonce);
      // Consumed before the write: a failure below cannot leave this nonce
      // good for a second attempt.
      $this->nonceStore()->delete($nonce);

      if ($stored !== $binding) {
        // A replay of an already-used submission: back to the list, no key.
        $this->respondAtReturnUrl($form_state);
        return;
      }

      $result = $this->issue($form_state);
      if ($result === NULL) {
        $form_state->set('nonce', $this->mintNonce($form_state));
        $form_state->setRebuild();
        return;
      }

      $form_state->set('result', $result);
      // A POST rebuild is cached by default (FormBuilder::rebuildForm()),
      // which would write the plaintext secret into the form cache.
      $form_state->disableCache();
      $form_state->setRebuild();
    }
    finally {
      $this->lock->release($lock);
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function returnUrl(): Url {
    $url = parent::returnUrl();
    return $url->isRouted() && $url->getRouteName() === '<front>' ? $this->fallbackUrl() ?? $url : $url;
  }

  /**
   * The one-time credential result, rendered in place of the form fields.
   *
   * In the dialog the whole hull is swapped (HX-Retarget/HX-Reselect), so
   * the footer's Create button is replaced by Done. Done carries
   * `data-dialog-reload`, the opt-in `island.dialog.js` honours to reload the
   * current screen instead of closing in place, so the new key is listed; the
   * close control has no such attribute and simply closes.
   *
   * @param array<string, mixed> $form
   *   The form render array to fill.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $warning
   *   The note above the credentials.
   * @param array<string, string> $result
   *   The issued key; its secret is present only in this response.
   * @param array<string, mixed> $more
   *   Elements below the credentials.
   *
   * @return array<string, mixed>
   *   The result form.
   */
  protected function buildResult(array $form, string|TranslatableMarkup $warning, array $result, array $more = []): array {
    if ($this->isDialogRequest()) {
      $form['#attached']['http_header'][] = ['HX-Retarget', '#' . CreateActionSource::TARGET_ID, TRUE];
      $form['#attached']['http_header'][] = ['HX-Reselect', 'dialog:not(dialog dialog)', TRUE];
      $form['#attached']['http_header'][] = ['HX-Reswap', 'innerHTML', TRUE];
    }
    $form['warning'] = [
      '#type' => 'component',
      '#component' => 'bb_theme:note',
      '#props' => ['tone' => 'attention'],
      '#slots' => ['body' => $warning],
      '#picker_region' => 'lines',
    ];
    $form['client_id_label'] = $this->caption($this->t('Client ID'));
    $form['client_id'] = $this->copyItem($result['client_id'], $this->t('Copy the client ID')) + ['#picker_region' => 'lines'];
    $form['secret_label'] = $this->caption($this->t('Secret'));
    $form['secret'] = $this->copyItem($result['secret'], $this->t('Copy the secret')) + ['#picker_region' => 'lines'];
    $form += $more;
    $form['actions'] = [
      '#type' => 'actions',
      'done' => $this->returnButton('primary', $this->t('Done'), ['data-dialog-reload' => 'data-dialog-reload']),
    ];
    $this->attachDialogHtmx($form);
    return $form;
  }

  /**
   * A value with its copy button.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function copyItem(string $value, TranslatableMarkup $label): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:setup_command',
      '#props' => ['command' => $value, 'label' => (string) $label],
    ];
  }

  /**
   * A short caption line above a copy item.
   *
   * @return array<string, mixed>
   *   The caption render array.
   */
  protected function caption(TranslatableMarkup $text): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:text',
      '#props' => ['text' => (string) $text, 'size' => 'meta', 'tone' => 'light'],
      '#picker_region' => 'lines',
    ];
  }

  /**
   * Mints and stores a fresh nonce for this form's binding.
   */
  private function mintNonce(FormStateInterface $form_state): string {
    $nonce = Crypt::randomBytesBase64(32);
    $this->nonceStore()->setWithExpire($nonce, $this->nonceBinding($form_state), self::NONCE_TTL);
    return $nonce;
  }

  /**
   * The expiring store of valid-but-unconsumed submission nonces.
   */
  private function nonceStore(): KeyValueStoreExpirableInterface {
    return $this->keyValueExpirableFactory->get($this->nonceCollection());
  }

}
