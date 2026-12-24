<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Hook;

use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Template\Attribute;
use Drupal\Core\Url;
use Drupal\bb_core\Access\VpnSharing;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Form\OverlayTrigger;

/**
 * Offers what belongs to the VPN login server below its field.
 */
final class VpnClientHooks {

  use StringTranslationTrait;

  public function __construct(
    private readonly VpnSharing $sharing,
  ) {}

  /**
   * Adds the sign-in client and the shared network to the workspace settings.
   *
   * @param array<string, mixed> $form
   *   The settings form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Its state.
   */
  #[Hook('form_bb_workspace_settings_form_alter')]
  public function settingsFormAlter(array &$form, FormStateInterface $form_state): void {
    $form_object = $form_state->getFormObject();
    $workspace = $form_object instanceof EntityFormInterface ? $form_object->getEntity() : NULL;
    if (!$workspace instanceof BbWorkspaceInterface || $workspace->isNew()) {
      return;
    }
    // Another workspace may attach, detach or be renamed.
    $form['#cache']['tags'][] = 'bb_workspace_list';
    $weight = $form['vpn_login_server']['#weight'] ?? 5;
    if (!$workspace->get('vpn_network')->isEmpty()) {
      // Field access hides the widget; show the address it is locked to.
      $form['vpn_login_server_locked'] = [
        '#type' => 'textfield',
        '#title' => $this->t('VPN login server'),
        '#default_value' => $workspace->get('vpn_login_server')->value,
        '#description' => $this->t('This workspace uses the private network of @name, which sets the address.', ['@name' => $this->sharing->owner($workspace)->label()]),
        '#disabled' => TRUE,
        '#weight' => $weight,
      ];
      $form['vpn_sharing'] = $this->button('bb_api_key.vpn_sharing', $workspace, (string) $this->t('Detach from this network'), $weight + 0.5);
      return;
    }
    $has_server = !$workspace->get('vpn_login_server')->isEmpty();
    if ($has_server) {
      $form['vpn_client'] = $this->button('bb_api_key.vpn_client', $workspace, (string) $this->t('VPN sign-in client'), $weight + 0.5);
    }
    $label = $has_server || $this->sharing->attached($workspace) !== []
      ? $this->t('Share this network')
      : $this->t("Join another workspace's network");
    $form['vpn_sharing'] = $this->button('bb_api_key.vpn_sharing', $workspace, (string) $label, $weight + 0.6);
  }

  /**
   * A button that opens a dialog of the workspace over its settings.
   *
   * @return array<string, mixed>
   *   The component.
   */
  private function button(string $route, BbWorkspaceInterface $workspace, string $label, float $weight): array {
    $url = Url::fromRoute($route, ['bb_workspace' => $workspace->getSlug()]);
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:button',
      '#attached' => ['library' => ['core/drupal.htmx']],
      '#props' => [
        'label' => $label,
        'href' => $url->toString(),
        'variant' => 'neutral',
        'attributes' => new Attribute(OverlayTrigger::attributes($url)),
      ],
      '#weight' => $weight,
    ];
  }

}
