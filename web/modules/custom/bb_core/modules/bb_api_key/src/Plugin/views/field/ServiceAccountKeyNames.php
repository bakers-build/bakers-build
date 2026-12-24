<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Plugin\views\field;

use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\user\UserInterface;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\ResultRow;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The names of one row's managed keys.
 */
#[ViewsField('bb_service_account_key_names')]
final class ServiceAccountKeyNames extends FieldPluginBase {

  /**
   * Reads each row's managed consumers.
   */
  protected ServiceAccountManager $serviceAccountManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->serviceAccountManager = $container->get(ServiceAccountManager::class);
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function query(): void {
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>|string
   *   The key names; empty for a non-user row or without a key.
   */
  public function render(ResultRow $values) {
    $user = $this->getEntity($values);
    if (!$user instanceof UserInterface) {
      return '';
    }
    $names = array_map(static fn ($consumer): string => (string) $consumer->label(), $this->serviceAccountManager->managedConsumers($user));
    return ['#plain_text' => implode(', ', $names), '#cache' => ['max-age' => 0]];
  }

}
