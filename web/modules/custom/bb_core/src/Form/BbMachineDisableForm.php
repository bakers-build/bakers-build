<?php

declare(strict_types=1);

namespace Drupal\bb_core\Form;

use Drupal\Core\Entity\ContentEntityConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\bb_core\Conductor\ActivitySwitch;
use Drupal\bb_core\Conductor\MachineRemovalGuard;
use Drupal\bb_core\Entity\BbMachineInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirms Disable machine, or Enable machine on a disabled one.
 *
 * None of a disabled machine's runners takes work; each keeps its own switch.
 * Runs already in flight go on, so an online runner does not refuse it. The
 * posted state says what the page was rendered from, so a stale or repeated
 * confirm never toggles back.
 */
final class BbMachineDisableForm extends ContentEntityConfirmFormBase {

  use DeleteDialogFormTrait;

  /**
   * Names the machine's runners.
   */
  protected MachineRemovalGuard $guard;

  /**
   * Writes the confirmed state.
   */
  protected ActivitySwitch $activitySwitch;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->guard = $container->get('bb_core.machine_removal_guard');
    $form->activitySwitch = $container->get(ActivitySwitch::class);
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = parent::buildForm($form, $form_state);
    $form['#attributes']['data-hx-boost'] = 'false';
    $active = $this->machine()->isPublished();
    $form['bb_from_active'] = ['#type' => 'hidden', '#value' => $active ? '1' : '0'];
    $form['consequences'] = [
      '#type' => 'component',
      '#component' => 'bb_theme:note',
      '#props' => ['tone' => 'attention'],
      '#slots' => [
        'body' => [
          'sentence' => [
            '#markup' => $active
              ? $this->t("No runner of this machine takes work, later registered ones included. Their open tickets move to the newest active runner of the same owner in the same project, or lose their runner. Work already in flight is not cancelled.")
              : $this->t('Each runner returns to its own state: an enabled one takes work again, a disabled one stays disabled. Tickets moved away stay where they are.'),
          ],
          'runners' => [
            '#theme' => 'item_list',
            '#items' => array_values(array_map(static fn ($conductor): string => (string) $conductor->label(), $this->guard->conductors($this->machine()))),
          ],
        ],
      ],
      '#weight' => -10,
    ];
    unset($form['description']);
    $this->attachDeleteDialog($form);
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $form_state->setRedirectUrl($this->getCancelUrl());
    $machine = $this->entityTypeManager->getStorage('bb_machine')->loadUnchanged($this->machine()->id());
    $from = $form_state->getUserInput()['bb_from_active'] ?? NULL;
    if (!$machine instanceof BbMachineInterface || $from !== ($machine->isPublished() ? '1' : '0')) {
      $this->messenger()->addError($this->t('This action is no longer available. The machine shows its current state.'));
      return;
    }
    try {
      $this->activitySwitch->set($machine, $from === '0', $this->currentUser());
    }
    catch (\InvalidArgumentException) {
      $this->messenger()->addError($this->t('The machine could not be saved. It shows its last saved state.'));
      return;
    }
    $this->messenger()->addStatus($from === '1'
      ? $this->t('Disabled %label.', ['%label' => $machine->label()])
      : $this->t('Enabled %label.', ['%label' => $machine->label()]));
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->machine()->isPublished()
      ? $this->t('Disable @label', ['@label' => $this->machine()->label()])
      : $this->t('Enable @label', ['@label' => $this->machine()->label()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->machine()->isPublished() ? $this->t('Disable machine') : $this->t('Enable machine');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return $this->machine()->toUrl();
  }

  /**
   * The machine being disabled.
   */
  private function machine(): BbMachineInterface {
    $machine = $this->getEntity();
    assert($machine instanceof BbMachineInterface);
    return $machine;
  }

}
