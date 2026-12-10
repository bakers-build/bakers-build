<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\views\filter;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\ParamConverter\ParamConverterInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\views\Attribute\ViewsFilter;
use Drupal\views\Plugin\views\filter\InOperator;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Filters by an entity, offering only the viewable ones of one workspace.
 *
 * The workspace is the View's first argument (its slug), so a select never
 * lists another workspace's entities, and InOperator refuses any other id.
 * The views data names the entity type (`target_entity_type`) and the field
 * path to its workspace (`workspace_field`).
 */
#[ViewsFilter('bb_workspace_entity')]
final class BbWorkspaceEntity extends InOperator {

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The workspace slug converter.
   */
  protected ParamConverterInterface $workspaceConverter;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->workspaceConverter = $container->get('bb_core.paramconverter.workspace_slug');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getValueOptions(): array {
    $this->valueOptions = [];
    $slug = $this->view->args[0] ?? NULL;
    $workspace = is_scalar($slug) && (string) $slug !== ''
      ? $this->workspaceConverter->convert((string) $slug, ['type' => 'bb_workspace_slug'], 'bb_workspace', [])
      : NULL;
    if (!$workspace instanceof BbWorkspaceInterface) {
      return $this->valueOptions;
    }
    $storage = $this->entityTypeManager->getStorage($this->definition['target_entity_type']);
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition($this->definition['workspace_field'] ?? 'workspace_id', $workspace->id())
      ->sort('name')
      ->execute();
    foreach ($storage->loadMultiple($ids) as $id => $entity) {
      $this->valueOptions[$id] = (string) $entity->label();
    }
    return $this->valueOptions;
  }

}
