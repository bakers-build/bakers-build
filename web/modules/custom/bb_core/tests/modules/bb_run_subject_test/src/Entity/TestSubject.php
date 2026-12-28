<?php

declare(strict_types=1);

namespace Drupal\bb_run_subject_test\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbContentEntityBase;
use Drupal\bb_core\Entity\RunSubjectInterface;

/**
 * Something a run works on that is not a ticket.
 */
#[ContentEntityType(
  id: 'bb_test_subject',
  label: new TranslatableMarkup('Test subject'),
  entity_keys: ['id' => 'id', 'uuid' => 'uuid'],
  base_table: 'bb_test_subject',
)]
final class TestSubject extends BbContentEntityBase implements RunSubjectInterface {

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['project_id'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Project'))
      ->setSetting('target_type', 'bb_project');
    $fields['phase'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Phase'))
      ->setDefaultValue('open');
    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function getProjectId(): int {
    return (int) $this->get('project_id')->target_id;
  }

  /**
   * {@inheritdoc}
   */
  public function getRunField(): string {
    return 'test_subject_id';
  }

  /**
   * {@inheritdoc}
   */
  public function getRunBundle(): string {
    return 'test_subject';
  }

  /**
   * {@inheritdoc}
   */
  public function getRunStartState(): string {
    return (string) $this->get('phase')->value;
  }

}
