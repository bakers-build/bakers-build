<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbThread;

/**
 * Reading a thread follows its project; only ThreadLifecycle writes one.
 *
 * Administrators are refused too: a thread opens an agent on its runner, which
 * is its owner's machine.
 */
final class BbThreadAccessControlHandler extends EntityAccessControlHandler {

  private const string REFUSAL = 'Threads change only through their runner\'s owner.';

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    assert($entity instanceof BbThread);
    $project = $entity->get('project_id')->entity;
    if ($operation === 'view' && $project instanceof BbProjectInterface) {
      return AccessResult::allowedIf($project->access('view', $account))
        ->addCacheableDependency($project->access('view', $account, TRUE))
        ->addCacheableDependency($entity);
    }
    return AccessResult::forbidden(self::REFUSAL)->addCacheableDependency($entity);
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::forbidden(self::REFUSAL);
  }

  /**
   * {@inheritdoc}
   */
  protected function checkFieldAccess($operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    return $operation === 'edit'
      ? AccessResult::forbidden(self::REFUSAL)
      : parent::checkFieldAccess($operation, $field_definition, $account, $items);
  }

}
