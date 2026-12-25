<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Field\FieldFormatter;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Derive\ConductorDeriver;
use Drupal\bb_core\Entity\BbConductorInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The tickets taken on by a conductor's machine against its places, as a meter.
 *
 * "2 / 4 tickets" with the filled share and a `data-utilization`
 * level; without a linked machine "Unknown capacity", with neither number
 * nor share. The markup lives in `bb-conductor-utilization.html.twig`.
 */
#[FieldFormatter(
  id: 'bb_conductor_utilization',
  label: new TranslatableMarkup('Runner utilization meter'),
  field_types: ['string'],
)]
final class BbConductorUtilizationFormatter extends FormatterBase {

  /**
   * Derives the conductor's load values.
   */
  protected ConductorDeriver $conductorDeriver;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->conductorDeriver = $container->get(ConductorDeriver::class);
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public static function isApplicable(FieldDefinitionInterface $field_definition): bool {
    return $field_definition->getTargetEntityTypeId() === 'bb_conductor';
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int, array<string, mixed>>
   *   The meter.
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $conductor = $items->getEntity();
    if (!$conductor instanceof BbConductorInterface) {
      return [];
    }
    [$current, $max] = $this->conductorDeriver->nodeCapacity($conductor) ?? [0, 0];
    $build = [
      '#theme' => 'bb_conductor_utilization',
      '#label' => $this->conductorDeriver->nodeLoadLabel($conductor),
      '#level' => $this->conductorDeriver->nodeLoadLevel($conductor),
      // No share without a known capacity above zero.
      '#share' => $max > 0 ? (int) round($current / $max * 100) : NULL,
    ];
    $metadata = CacheableMetadata::createFromObject($conductor);
    $machine = $conductor->getMachine();
    if ($machine !== NULL) {
      $metadata->addCacheableDependency($machine)->addCacheableDependency($machine->get('tickets_taken'));
    }
    $metadata->applyTo($build);
    return [0 => $build];
  }

}
