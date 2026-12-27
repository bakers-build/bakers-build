<?php

declare(strict_types=1);

namespace Drupal\bb_track\Storage;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\bb_core\Entity\EntityDeleteRules;
use Drupal\bb_track\Entity\MilestoneFee;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Refuses writes that did not pass AccountFees, whose locks and checks count.
 */
final class MilestoneFeeStorage extends SqlContentEntityStorage {

  /**
   * The delete rules that take a fee along with its account.
   */
  protected EntityDeleteRules $deleteRules;

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    $instance = parent::createInstance($container, $entity_type);
    $instance->deleteRules = $container->get('bb_core.entity_delete_rules');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function save($entity) {
    $this->requireChecked($entity);
    return parent::save($entity);
  }

  /**
   * {@inheritdoc}
   */
  public function delete(array $entities): void {
    foreach ($entities as $entity) {
      if (!$this->deleteRules->isCascading($entity)) {
        $this->requireChecked($entity);
      }
    }
    parent::delete($entities);
  }

  /**
   * Throws unless AccountFees marked the entity.
   */
  private function requireChecked(EntityInterface $entity): void {
    if (!$entity instanceof MilestoneFee || !$entity->checkedWrite) {
      throw new EntityStorageException('Milestone fees are written by AccountFees only.');
    }
  }

}
