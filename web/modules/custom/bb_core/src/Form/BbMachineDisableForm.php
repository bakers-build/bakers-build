<?php

declare(strict_types=1);

namespace Drupal\bb_core\Form;

use Drupal\Core\Entity\ContentEntityConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\bb_core\Conductor\MachineRemovalGuard;
use Drupal\bb_core\Entity\BbMachineInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirms Disable machine: every runner of the machine stops taking work.
 *
 * Each runner is saved inactive, so the deactivation hook moves its open
 * tickets to the owner's newest active runner in the same project. Refused
 * while the machine is in use, like Delete.
 */
final class BbMachineDisableForm extends ContentEntityConfirmFormBase {

  use DeleteDialogFormTrait;

  /**
   * What blocks removing a machine.
   */
  protected MachineRemovalGuard $guard;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->guard = $container->get('bb_core.machine_removal_guard');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = parent::buildForm($form, $form_state);
    $form['#attributes']['data-hx-boost'] = 'false';
    $machine = $this->machine();
    $blockers = $this->guard->blockers($machine);
    $form['consequences'] = [
      '#type' => 'component',
      '#component' => 'bb_theme:note',
      '#props' => ['tone' => 'attention'],
      '#slots' => [
        'body' => [
          'sentence' => ['#markup' => $this->t('These runners stop taking work. Their open tickets move to your newest active runner in the same project; runs and tickets keep their history.')],
          'runners' => [
            '#theme' => 'item_list',
            '#items' => array_values(array_map(static fn ($conductor): string => (string) $conductor->label(), $this->guard->conductors($machine))),
          ],
        ],
      ],
      '#weight' => -10,
    ];
    if ($blockers !== []) {
      $form['consequences'] = ['blocked' => $this->guard->blockedMessage($machine, $blockers), '#weight' => -10];
      $form['actions']['submit']['#access'] = FALSE;
      unset($form['description']);
    }
    $this->attachDeleteDialog($form);
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $machine = $this->machine();
    // A runner came online while the form was open: show the refusal.
    if ($this->guard->blockers($machine) !== []) {
      $form_state->setRebuild();
      return;
    }
    foreach ($this->guard->conductors($machine) as $conductor) {
      if ($conductor->get('active')->value) {
        $conductor->set('active', FALSE)->save();
      }
    }
    $this->messenger()->addStatus($this->t('Disabled %label.', ['%label' => $machine->label()]));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Disable @label', ['@label' => $this->machine()->label()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Disable machine');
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
