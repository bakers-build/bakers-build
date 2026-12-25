<?php

declare(strict_types=1);

namespace Drupal\bb_core\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Template\Attribute;
use Drupal\bb_core\Entity\BbMachineInterface;

/**
 * Machine Settings: its edit form as a page, with Delete and Disable apart.
 */
final class BbMachineForm extends BbContentEntityFormBase {

  /**
   * {@inheritdoc}
   *
   * Only a service account's machine is edited by someone else than its owner.
   */
  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    $machine = $this->entity;
    if (isset($form['ssh_user']) && $machine instanceof BbMachineInterface
      && (int) $machine->get('owner_user_id')->target_id !== (int) $this->currentUser()->id()) {
      $form['ssh_user']['widget'][0]['value']['#description'] = $this->t("Everyone who sees this machine signs in as this user and gets its rights, including access to the runners' tokens.");
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * The danger zone is built only for who may delete the machine.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = parent::buildForm($form, $form_state);
    if (isset($form['danger_zone'])) {
      $form['danger_zone']['#slots']['actions']['disable'] = $this->disableAction();
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @return array{0: \Drupal\Core\StringTranslation\TranslatableMarkup, 1: \Drupal\Core\StringTranslation\TranslatableMarkup}
   *   The label and description.
   */
  protected function dangerZoneText(): array {
    return [
      $this->t('Delete machine'),
      $this->t('Deletes this machine and its runners, if none of them ever ran or holds a ticket. The confirmation names what goes with it.'),
    ];
  }

  /**
   * The danger zone's Disable row, opening its confirmation over Settings.
   *
   * @return array<string, mixed>
   *   The `danger_action` component.
   */
  private function disableAction(): array {
    $url = $this->entity->toUrl('disable-form');
    $label = (string) $this->t('Disable machine');
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:danger_action',
      '#props' => [
        'title' => $label,
        'description' => (string) $this->t('Stops every runner of this machine taking work and moves their open tickets to your other runners. Runs and tickets keep their history.'),
      ],
      '#slots' => [
        'action' => [
          '#type' => 'component',
          '#component' => 'bb_theme:button',
          '#attached' => ['library' => ['core/drupal.htmx']],
          '#props' => [
            'label' => $label,
            'href' => $url->toString(),
            'variant' => 'danger',
            'attributes' => new Attribute(OverlayTrigger::attributes($url)),
          ],
        ],
      ],
    ];
  }

}
