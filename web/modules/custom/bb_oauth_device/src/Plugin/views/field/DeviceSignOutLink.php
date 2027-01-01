<?php

declare(strict_types=1);

namespace Drupal\bb_oauth_device\Plugin\views\field;

use Drupal\Core\Url;
use Drupal\bb_core\Form\OverlayTrigger;
use Drupal\simple_oauth\Entity\Oauth2TokenInterface;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\ResultRow;

/**
 * A device row's link to its sign-out form, opened as a dialog over the list.
 */
#[ViewsField('bb_device_sign_out_link')]
final class DeviceSignOutLink extends FieldPluginBase {

  /**
   * {@inheritdoc}
   */
  public function query(): void {
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>|string
   *   The link render array, or an empty string without a device.
   */
  public function render(ResultRow $values) {
    $token = $this->getEntity($values);
    if (!$token instanceof Oauth2TokenInterface) {
      return '';
    }
    $url = Url::fromRoute('bb_oauth_device.sign_out', [
      'user' => $token->get('auth_user_id')->target_id,
      'device' => $token->get('bb_device_id')->value,
    ]);
    return [
      '#type' => 'link',
      '#title' => $this->t('Sign out'),
      '#url' => (clone $url)->setOption('attributes', OverlayTrigger::attributes($url)),
      '#access' => $url->access(NULL, TRUE),
      '#attached' => ['library' => ['core/drupal.htmx']],
      '#cache' => ['contexts' => ['url.path', 'url.query_args']],
    ];
  }

}
