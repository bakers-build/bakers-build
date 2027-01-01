<?php

declare(strict_types=1);

namespace Drupal\bb_core\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Access\BbThreadAccessControlHandler;
use Drupal\bb_core\Access\BbThreadQueryAccessHandler;
use Drupal\state_machine\Plugin\Field\FieldType\StateItemInterface;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;

/**
 * An agent conversation in a project, optionally about one of its tickets.
 *
 * It only says where an agent is opened; bakers stores no messages except the
 * context it starts with. Everyone who reads the project reads it, and
 * ThreadLifecycle makes its moves.
 */
#[ContentEntityType(
  id: 'bb_thread',
  label: new TranslatableMarkup('bakers.build thread'),
  label_collection: new TranslatableMarkup('bakers.build threads'),
  label_singular: new TranslatableMarkup('bakers.build thread'),
  label_plural: new TranslatableMarkup('bakers.build threads'),
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'label' => 'title', 'owner' => 'owner_user_id'],
  handlers: [
    'access' => BbThreadAccessControlHandler::class,
    'query_access' => BbThreadQueryAccessHandler::class,
  ],
  admin_permission: 'administer bakers',
  constraints: ['BbThreadProject' => []],
  base_table: 'bb_thread',
  additional: [
    // Read by the workspace resolver and the rank fence.
    'bb_workspace_path' => ['project_id', 'group_id', 'workspace_id'],
    // Its query handler materializes readable project ids, so the JSON:API
    // filter-access hook must cover it explicitly.
    'bb_jsonapi_filter_scope' => TRUE,
  ],
)]
final class BbThread extends BbContentEntityBase implements RunSubjectInterface, EntityOwnerInterface {

  public const int TITLE_MAX_LENGTH = 255;

  public const int CONTEXT_MAX_LENGTH = 8000;

  /**
   * What the branch of every thread worktree starts with.
   */
  public const string BRANCH_PREFIX = 'thread/';

  use EntityOwnerTrait;
  use BbBaseFieldsTrait;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['title'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Title'))
      ->setRequired(TRUE)
      ->setSetting('max_length', self::TITLE_MAX_LENGTH);
    $fields['project_id'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Project'))
      ->setRequired(TRUE)
      ->setSetting('target_type', 'bb_project');
    $fields['ticket_id'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Ticket'))
      ->setSetting('target_type', 'bb_ticket');
    $fields['context'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Context'))
      ->setDescription(new TranslatableMarkup('What its agent knows from the start.'));
    // Empty once the runner was deleted.
    $fields['conductor_id'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Runner'))
      ->setSetting('target_type', 'bb_conductor');
    // Empty: no worktree of its own, so on the host the agent may only read.
    $fields['branch_name'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Branch'))
      ->setDescription(new TranslatableMarkup("The branch of the thread's own worktree, set at creation."))
      ->setSetting('max_length', 255);
    $fields['owner_user_id'] = static::anonymousOwnerBaseFieldDefinition(0);
    $fields['state'] = BaseFieldDefinition::create('state')
      ->setLabel(new TranslatableMarkup('State'))
      ->setRequired(TRUE)
      ->setSetting('workflow', 'bb_thread');
    // No label constraints: only ThreadLifecycle writes them, for the owner and
    // from the project's workspace.
    $fields['labels'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Labels'))
      ->setSetting('target_type', 'bb_term')
      ->setSetting('handler', 'bb_label_in_entity_workspace')
      ->setSetting('handler_settings', ['target_bundles' => ['label' => 'label']])
      ->setCardinality(BaseFieldDefinition::CARDINALITY_UNLIMITED);
    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function preSave(EntityStorageInterface $storage): void {
    parent::preSave($storage);
    // Nothing can run a thread without its runner.
    if ($this->getConductor() === NULL || $this->lostLabelWhileWaiting()) {
      $this->set('state', 'ended');
    }
  }

  /**
   * Whether a label was deleted before the runner could read it.
   *
   * It may have chosen the agent or the runtime, so the thread must not run
   * without it.
   */
  private function lostLabelWhileWaiting(): bool {
    $original = $this->getOriginal();
    return $original instanceof self
      && $original->getThreadState() === 'waiting'
      && $this->get('labels')->count() < $original->get('labels')->count();
  }

  /**
   * The thread's state.
   */
  public function getThreadState(): string {
    return (string) $this->get('state')->value;
  }

  /**
   * The branch of the thread's own worktree, or NULL when it has none.
   */
  public function getBranchName(): ?string {
    $branch = (string) $this->get('branch_name')->value;
    return $branch === '' ? NULL : $branch;
  }

  /**
   * What its agent knows from the start, or NULL when it was given nothing.
   */
  public function getContext(): ?string {
    $context = (string) $this->get('context')->value;
    return $context === '' ? NULL : $context;
  }

  /**
   * Applies a transition of the thread's workflow, without saving.
   *
   * @throws \InvalidArgumentException
   *   When the thread's state does not allow it.
   */
  public function applyMove(string $transition): void {
    $state = $this->get('state')->first();
    if (!$state instanceof StateItemInterface || !$state->isTransitionAllowed($transition)) {
      throw new \InvalidArgumentException(sprintf('The thread is %s and cannot take the move "%s".', $this->getThreadState(), $transition));
    }
    $state->applyTransitionById($transition);
  }

  /**
   * The runner the thread lives on, or NULL once it was deleted.
   */
  public function getConductor(): ?BbConductorInterface {
    $entity = $this->get('conductor_id')->entity;
    return $entity instanceof BbConductorInterface ? $entity : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getProjectId(): ?int {
    $value = $this->get('project_id')->target_id;
    return is_numeric($value) ? (int) $value : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getRunField(): string {
    return 'thread_id';
  }

  /**
   * {@inheritdoc}
   */
  public function getRunBundle(): string {
    return 'thread';
  }

  /**
   * {@inheritdoc}
   *
   * A thread has no steps, so no move of its own ends a run by this value.
   */
  public function getRunStartState(): string {
    return 'thread';
  }

}
