<?php

declare(strict_types=1);

namespace Drupal\bb_track\Access;

use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\entity\QueryAccess\ConditionGroup;
use Drupal\entity\QueryAccess\QueryAccessHandlerBase;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_track\BillingSheets;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Narrows billing sheet queries to the workspaces the user manages.
 */
final class BillingSheetQueryAccessHandler extends QueryAccessHandlerBase {

  /**
   * Constructs the handler.
   */
  public function __construct(
    EntityTypeInterface $entity_type,
    EntityTypeBundleInfoInterface $bundle_info,
    EventDispatcherInterface $event_dispatcher,
    AccountInterface $current_user,
    protected readonly EntityTypeManagerInterface $entities,
    protected readonly BillingSheets $sheets,
  ) {
    parent::__construct($entity_type, $bundle_info, $event_dispatcher, $current_user);
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    return new static(
      $entity_type,
      $container->get('entity_type.bundle.info'),
      $container->get('event_dispatcher'),
      $container->get('current_user'),
      $container->get('entity_type.manager'),
      $container->get('bb_track.billing_sheets'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function buildConditions($operation, AccountInterface $account): ConditionGroup {
    $conditions = new ConditionGroup('AND');
    $conditions->addCacheContexts(['user', 'user.permissions'])
      ->addCacheTags(['og_membership_list', 'config:og_role_list', 'bb_workspace_list']);
    if ($operation === 'delete' || $account->isAnonymous()) {
      return $conditions->alwaysFalse();
    }
    // shortcut: every workspace is checked per query; cache if they grow.
    $storage = $this->entities->getStorage('bb_workspace');
    $managed = array_keys(array_filter(
      $storage->loadMultiple(),
      fn($workspace): bool => $workspace instanceof BbWorkspaceInterface
        && $this->sheets->mayManage($account, $workspace),
    ));
    return $managed === [] ? $conditions->alwaysFalse() : $conditions->addCondition('workspace_id', $managed, 'IN');
  }

}
