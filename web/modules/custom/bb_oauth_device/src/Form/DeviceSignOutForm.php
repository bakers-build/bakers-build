<?php

declare(strict_types=1);

namespace Drupal\bb_oauth_device\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\bb_core\Form\DeleteDialogFormTrait;
use Drupal\bb_oauth_device\DeviceSessions;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirms signing out one of the current account's devices.
 */
final class DeviceSignOutForm extends ConfirmFormBase {

  use DeleteDialogFormTrait;

  public function __construct(
    protected DeviceSessions $devices,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get(DeviceSessions::class));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_oauth_device_sign_out_form';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Sign out this device?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('It loses access immediately, and so does everything that shares its sign-in, such as a runner. Your other devices stay signed in.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Sign out');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    return Url::fromRoute('view.bb_devices.page', ['user' => $this->currentUser()->id()]);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, string $device = ''): array {
    $form = parent::buildForm($form, $form_state);
    $form_state->set('device', $device);
    $this->attachDeleteDialog($form);
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Looks the device up as the current account's again, not as the path's.
    if ($this->devices->signOut($this->currentUser(), $form_state->get('device'))) {
      $this->messenger()->addStatus($this->t('Device signed out.'));
    }
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
