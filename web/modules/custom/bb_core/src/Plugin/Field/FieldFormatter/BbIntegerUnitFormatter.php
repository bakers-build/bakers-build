<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Field\FieldFormatter;

use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Statistics\Render\FigureFormat;
use Drupal\bb_core\Time\BbDate;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The integer followed by a unit, such as "42 s", as plain text.
 *
 * `format` can instead read seconds as a duration ("36 min") or abbreviate a
 * count ("96.0 K"); both leave a zero empty, as a run that has not reported.
 */
#[FieldFormatter(
  id: 'bb_integer_unit',
  label: new TranslatableMarkup('Integer with unit'),
  field_types: ['integer'],
)]
final class BbIntegerUnitFormatter extends FormatterBase {

  /**
   * The product date and duration formatter.
   */
  protected BbDate $date;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->date = $container->get(BbDate::class);
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public static function defaultSettings(): array {
    return ['unit' => '', 'format' => 'plain'] + parent::defaultSettings();
  }

  /**
   * {@inheritdoc}
   */
  public function settingsForm(array $form, FormStateInterface $form_state): array {
    $form = parent::settingsForm($form, $form_state);
    $form['unit'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Unit'),
      '#default_value' => $this->getSetting('unit'),
    ];
    $form['format'] = [
      '#type' => 'select',
      '#title' => $this->t('Format'),
      '#options' => [
        'plain' => $this->t('Plain'),
        'duration' => $this->t('Seconds as a duration'),
        'abbreviated' => $this->t('Abbreviated count'),
      ],
      '#default_value' => $this->getSetting('format'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int, array<string, mixed>>
   *   One text per item.
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $unit = (string) $this->getSetting('unit');
    $format = (string) $this->getSetting('format');
    $elements = [];
    foreach ($items as $delta => $item) {
      $value = (int) $item->get('value')->getValue();
      if ($format !== 'plain' && $value === 0) {
        continue;
      }
      $text = match ($format) {
        'duration' => $this->date->duration($value),
        'abbreviated' => FigureFormat::abbreviate($value),
        default => (string) $item->get('value')->getValue(),
      };
      $elements[$delta] = ['#plain_text' => trim($text . ' ' . $unit)];
    }
    return $elements;
  }

}
