<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\views\argument_default;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\views\Attribute\ViewsArgumentDefault;
use Drupal\views\Plugin\views\argument_default\ArgumentDefaultPluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The id of the route's entity, or of the entity one of its fields names.
 *
 * Reads the upcast route parameter rather than a URL index, so the argument
 * holds on every route that carries the entity, the HTMX refresh included.
 */
#[ViewsArgumentDefault(
  id: 'bb_route_entity',
  title: new TranslatableMarkup('Entity from the route'),
)]
final class BbRouteEntity extends ArgumentDefaultPluginBase implements CacheableDependencyInterface {

  /**
   * The route whose entity parameter is read.
   */
  protected RouteMatchInterface $routeMatch;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = new static($configuration, $plugin_id, $plugin_definition);
    $instance->routeMatch = $container->get('current_route_match');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, array<string, string>>
   *   The option defaults.
   */
  protected function defineOptions() {
    $options = parent::defineOptions();
    $options['entity_type'] = ['default' => ''];
    $options['field'] = ['default' => ''];
    return $options;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function buildOptionsForm(&$form, FormStateInterface $form_state): void {
    parent::buildOptionsForm($form, $form_state);
    $form['entity_type'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Route entity type'),
      '#default_value' => $this->options['entity_type'],
      '#required' => TRUE,
    ];
    $form['field'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Reference field'),
      '#description' => $this->t('Optional: return the target id or value of this field instead of the entity id.'),
      '#default_value' => $this->options['field'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getArgument(): int|string|null {
    $entity = $this->routeMatch->getParameter($this->options['entity_type']);
    if (!$entity instanceof FieldableEntityInterface || $entity->getEntityTypeId() !== $this->options['entity_type']) {
      return NULL;
    }
    $field = $this->options['field'];
    if ($field === '') {
      return $entity->id();
    }
    if (!$entity->hasField($field)) {
      return NULL;
    }
    $item = $entity->get($field);
    return $item->target_id ?? $item->value;
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge() {
    return Cache::PERMANENT;
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts() {
    return ['route'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags(): array {
    return [];
  }

}
