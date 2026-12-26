<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Field\FieldFormatter;

use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Conductor\MachineConnectionUrl;

/**
 * An SSH address as its copyable command; any other address shows nothing.
 */
#[FieldFormatter(
  id: 'bb_ssh_command',
  label: new TranslatableMarkup('SSH command'),
  description: new TranslatableMarkup('The copyable SSH command of a machine address.'),
  field_types: ['string'],
)]
final class BbSshCommandFormatter extends FormatterBase {

  /**
   * {@inheritdoc}
   *
   * @return array<int, array<string, mixed>>
   *   One command per SSH address.
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $elements = [];
    foreach ($items as $delta => $item) {
      $command = MachineConnectionUrl::sshCommand((string) $item->get('value')->getValue());
      if ($command === NULL) {
        continue;
      }
      $elements[$delta] = [
        '#type' => 'component',
        '#component' => 'bb_theme:setup_command',
        '#props' => [
          'command' => $command,
          'label' => (string) $this->t('Copy the SSH command'),
        ],
      ];
    }
    return $elements;
  }

}
