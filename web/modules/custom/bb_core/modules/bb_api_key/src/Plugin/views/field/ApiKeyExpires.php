<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Plugin\views\field;

use Drupal\bb_api_key\ApiKeyManager;
use Drupal\consumers\Entity\ConsumerInterface;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\EntityField;
use Drupal\views\ResultRow;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The key's expiry through its field formatter, or "Never" without an end.
 */
#[ViewsField('bb_api_key_expires')]
final class ApiKeyExpires extends EntityField {

  /**
   * Tells a key that never expires from a dated one.
   */
  protected ApiKeyManager $apiKeyManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->apiKeyManager = $container->get(ApiKeyManager::class);
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getItems(ResultRow $values) {
    $consumer = $this->getEntity($values);
    if ($consumer instanceof ConsumerInterface && $this->apiKeyManager->neverExpires($consumer)) {
      return [['rendered' => ['#markup' => $this->t('Never')]]];
    }
    return parent::getItems($values);
  }

}
