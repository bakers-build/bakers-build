<?php

declare(strict_types=1);

namespace Drupal\bb_track\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityHandlerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_track\BillingSheets;
use Drupal\bb_track\Entity\BillingSheet;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Every operation on a billing sheet needs the right to manage its workspace.
 */
final class BillingSheetAccess extends EntityAccessControlHandler implements EntityHandlerInterface {

  /**
   * Constructs the handler.
   */
  public function __construct(EntityTypeInterface $entity_type, protected BillingSheets $sheets) {
    parent::__construct($entity_type);
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    return new static($entity_type, $container->get('bb_track.billing_sheets'));
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    if ($operation === 'delete') {
      return AccessResult::forbidden('Billing sheets are never deleted.');
    }
    if ($operation === 'update') {
      return AccessResult::forbidden('Only the billing sheet service changes a sheet.');
    }
    assert($entity instanceof BillingSheet);
    $workspace = $entity->get('workspace_id')->entity;
    return $this->result($workspace instanceof BbWorkspaceInterface && $this->sheets->mayManage($account, $workspace))
      ->addCacheableDependency($entity);
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    $workspace = $context['workspace'] ?? NULL;
    return $this->result($workspace instanceof BbWorkspaceInterface && $this->sheets->mayManage($account, $workspace));
  }

  /**
   * The cacheable result for one answer.
   */
  private function result(bool $allowed): AccessResult {
    return ($allowed ? AccessResult::allowed() : AccessResult::forbidden())
      ->addCacheContexts(['user', 'user.permissions'])
      ->addCacheTags(['og_membership_list', 'config:og_role_list']);
  }

}
