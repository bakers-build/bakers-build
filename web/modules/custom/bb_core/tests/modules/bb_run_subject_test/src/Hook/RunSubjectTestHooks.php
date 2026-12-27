<?php

declare(strict_types=1);

namespace Drupal\bb_run_subject_test\Hook;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_run_subject_test\Entity\TestSubjectRun;

/**
 * Points runs at the test subject.
 */
final class RunSubjectTestHooks {

  /**
   * Implements hook_entity_type_alter().
   */
  #[Hook('entity_type_alter')]
  public function entityTypeAlter(array &$entity_types): void {
    $entity_types['bb_run']->setClass(TestSubjectRun::class);
  }

  /**
   * Implements hook_entity_base_field_info().
   */
  #[Hook('entity_base_field_info')]
  public function entityBaseFieldInfo(EntityTypeInterface $entity_type): array {
    if ($entity_type->id() !== 'bb_run') {
      return [];
    }
    return [
      'test_subject_id' => BaseFieldDefinition::create('entity_reference')
        ->setLabel(new TranslatableMarkup('Test subject'))
        ->setSetting('target_type', 'bb_test_subject'),
    ];
  }

}
