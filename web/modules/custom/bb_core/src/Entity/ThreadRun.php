<?php

declare(strict_types=1);

namespace Drupal\bb_core\Entity;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;

/**
 * A run that works on a thread.
 */
final class ThreadRun extends BbRun {

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The run entity type.
   * @param string $bundle
   *   This kind of run.
   * @param array<string, \Drupal\Core\Field\FieldDefinitionInterface> $base_field_definitions
   *   The fields every run has.
   */
  public static function bundleFieldDefinitions(EntityTypeInterface $entity_type, $bundle, array $base_field_definitions): array {
    $thread = clone $base_field_definitions['thread_id'];
    assert($thread instanceof BaseFieldDefinition);
    return ['thread_id' => $thread->setRequired(TRUE)];
  }

  /**
   * {@inheritdoc}
   */
  public function getSubject(): ?BbThread {
    $entity = $this->get('thread_id')->entity;
    return $entity instanceof BbThread ? $entity : NULL;
  }

}
