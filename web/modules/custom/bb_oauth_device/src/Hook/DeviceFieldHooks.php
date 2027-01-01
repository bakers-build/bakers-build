<?php

declare(strict_types=1);

namespace Drupal\bb_oauth_device\Hook;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Declares what links a token to the device that signed in.
 */
final class DeviceFieldHooks {

  /**
   * Implements hook_entity_base_field_info().
   *
   * Every renewal replaces both tokens, so the device lives on each of them.
   *
   * @return array<string, \Drupal\Core\Field\BaseFieldDefinition>
   *   The base field definitions this hook adds.
   */
  #[Hook('entity_base_field_info')]
  public function entityBaseFieldInfo(EntityTypeInterface $entity_type): array {
    if ($entity_type->id() !== 'oauth2_token') {
      return [];
    }
    return [
      'bb_device_id' => BaseFieldDefinition::create('string')
        ->setLabel(new TranslatableMarkup('Device ID'))
        ->setDescription(new TranslatableMarkup('Shared by every token of one confirmed device, over all renewals.'))
        ->setSetting('max_length', 36),
      'bb_device_name' => BaseFieldDefinition::create('string')
        ->setLabel(new TranslatableMarkup('Device name'))
        ->setDescription(new TranslatableMarkup('The name the machine gave itself, unverified.')),
      'bb_device_signed_in' => BaseFieldDefinition::create('timestamp')
        ->setLabel(new TranslatableMarkup('Signed in'))
        ->setDescription(new TranslatableMarkup('When the device got its first tokens.')),
    ];
  }

  /**
   * Implements hook_views_data_alter().
   *
   * @param array<string, mixed> $data
   *   The Views data to alter.
   */
  #[Hook('views_data_alter')]
  public function viewsDataAlter(array &$data): void {
    if (isset($data['oauth2_token'])) {
      $data['oauth2_token']['bb_device_sign_out_link'] = [
        'title' => new TranslatableMarkup('Sign out link'),
        'help' => new TranslatableMarkup('Link to the owner-only form that signs the device out.'),
        'field' => ['id' => 'bb_device_sign_out_link'],
      ];
    }
  }

}
