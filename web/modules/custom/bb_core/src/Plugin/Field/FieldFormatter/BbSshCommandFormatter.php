<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Field\FieldFormatter;

use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Conductor\MachineConnectionUrl;
use Drupal\bb_core\Entity\BbMachineInterface;

/**
 * The copyable SSH command of each way to a machine, the direct one first.
 *
 * An address other than SSH shows nothing. The private network's command says
 * what it needs: the web cannot know whether the reader's computer is in there.
 */
#[FieldFormatter(
  id: 'bb_ssh_command',
  label: new TranslatableMarkup('SSH command'),
  description: new TranslatableMarkup('The copyable SSH commands of a machine.'),
  field_types: ['string'],
)]
final class BbSshCommandFormatter extends FormatterBase {

  /**
   * {@inheritdoc}
   */
  public static function isApplicable(FieldDefinitionInterface $field_definition): bool {
    return $field_definition->getTargetEntityTypeId() === 'bb_machine' && $field_definition->getName() === 'connection_url';
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int, array<string, mixed>>
   *   One element: a command per known way, and the private network's note.
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $machine = $items->getEntity();
    assert($machine instanceof BbMachineInterface);
    $elements = [];
    $direct = $machine->getDirectUrl();
    $command = $direct === NULL ? NULL : MachineConnectionUrl::sshCommand($direct);
    if ($command !== NULL) {
      $elements[] = $this->command($command, (string) $this->t('Copy the SSH command'));
    }
    $private = $machine->getPrivateUrl();
    $command = $private === NULL ? NULL : MachineConnectionUrl::sshCommand($private);
    if ($command !== NULL) {
      $elements[] = $this->command($command, (string) $this->t('Copy the private network SSH command'));
      $elements[] = [
        '#type' => 'component',
        '#component' => 'bb_theme:note',
        '#slots' => [
          'body' => ['#plain_text' => $this->t('Only in the private network. Run bakers tailscale up once on your computer.')],
        ],
      ];
    }
    if ($elements === []) {
      return [];
    }
    // One element for the one address: UI Patterns renders one per field item.
    return [
      [
        '#type' => 'component',
        '#component' => 'bb_theme:zone',
        '#props' => ['inset' => 'none', 'gap' => 'sm'],
        '#slots' => ['content' => $elements],
      ],
    ];
  }

  /**
   * One command with its Copy control.
   *
   * @return array<string, mixed>
   *   The component.
   */
  private function command(string $command, string $label): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:setup_command',
      '#props' => ['command' => $command, 'label' => $label],
    ];
  }

}
