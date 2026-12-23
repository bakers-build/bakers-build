<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Hook;

use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Template\Attribute;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Form\OverlayTrigger;

/**
 * Offers the VPN sign-in client below the login server it belongs to.
 */
final class VpnClientHooks {

  use StringTranslationTrait;

  /**
   * Adds the link to the workspace settings, once a login server is saved.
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
    if (!$workspace instanceof BbWorkspaceInterface || $workspace->isNew() || $workspace->get('vpn_login_server')->isEmpty()) {
      return;
    }
    $url = Url::fromRoute('bb_api_key.vpn_client', ['bb_workspace' => $workspace->getSlug()]);
    $form['vpn_client'] = [
      '#type' => 'component',
      '#component' => 'bb_theme:button',
      '#attached' => ['library' => ['core/drupal.htmx']],
      '#props' => [
        'label' => (string) $this->t('VPN sign-in client'),
        'href' => $url->toString(),
        'variant' => 'neutral',
        'attributes' => new Attribute(OverlayTrigger::attributes($url)),
      ],
      '#weight' => ($form['vpn_login_server']['#weight'] ?? 5) + 0.5,
    ];
  }

}
