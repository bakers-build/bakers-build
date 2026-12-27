<?php

declare(strict_types=1);

namespace Drupal\bb_core\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Access\BbMilestoneAccess;
use Drupal\bb_core\Access\BbMilestoneQueryAccessHandler;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * A milestone of a project's plan, which its tickets may work towards.
 *
 * It holds no fee, release or account: billing refers to a milestone, never
 * the reverse.
 */
#[ContentEntityType(
  id: 'bb_milestone',
  label: new TranslatableMarkup('Milestone'),
  label_collection: new TranslatableMarkup('Milestones'),
  label_singular: new TranslatableMarkup('milestone'),
  label_plural: new TranslatableMarkup('milestones'),
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'label' => 'name'],
  handlers: [
    'access' => BbMilestoneAccess::class,
    'query_access' => BbMilestoneQueryAccessHandler::class,
  ],
  base_table: 'bb_milestone',
)]
final class BbMilestone extends BbContentEntityBase {

  use BbNameTrait;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['name'] = static::nameBaseFieldDefinition(NULL)
      ->addConstraint('BbEnvironmentUniquePerProject', [
        'message' => 'A milestone named %name already exists in this project.',
      ]);
    $fields['project_id'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Project'))
      ->setSetting('target_type', 'bb_project')
      ->setRequired(TRUE);
    // A string: bb_core does not depend on the datetime module.
    $fields['date'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Date'))
      ->setDescription(new TranslatableMarkup('The planned day, YYYY-MM-DD.'))
      ->setSetting('max_length', 10)
      ->addPropertyConstraints('value', ['Callback' => ['callback' => [self::class, 'validateDate']]]);
    return $fields;
  }

  /**
   * Refuses anything but a calendar day.
   */
  public static function validateDate(mixed $value, ExecutionContextInterface $context): void {
    if ($value === NULL || $value === '') {
      return;
    }
    $day = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);
    if ($day === FALSE || $day->format('Y-m-d') !== $value) {
      $context->addViolation('Enter a date as YYYY-MM-DD.');
    }
  }

  /**
   * The project this milestone belongs to.
   */
  public function getProject(): ?BbProjectInterface {
    $project = $this->get('project_id')->entity;
    return $project instanceof BbProjectInterface ? $project : NULL;
  }

  /**
   * The planned day as YYYY-MM-DD, if any.
   */
  public function getDate(): ?string {
    return $this->get('date')->value ?: NULL;
  }

}
