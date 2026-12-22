<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\entity\QueryAccess\ConditionGroup;
use Drupal\entity\QueryAccess\QueryAccessHandler;
use Drupal\entity\QueryAccess\QueryAccessHandlerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Lists only rows whose parent entity the requesting account may view.
 */
abstract class BbReadableParentQueryAccessHandler extends QueryAccessHandler {

  /**
   * Constructs a BbReadableParentQueryAccessHandler.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The entity type definition.
   * @param \Drupal\Core\Entity\EntityTypeBundleInfoInterface $bundle_info
   *   The bundle info.
   * @param \Symfony\Component\EventDispatcher\EventDispatcherInterface $event_dispatcher
   *   The event dispatcher.
   * @param \Drupal\Core\Session\AccountInterface $current_user
   *   The current user.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Used to load the requesting account's readable parents.
   * @param \Drupal\Core\Session\AccountSwitcherInterface $accountSwitcher
   *   Switches to the supplied account before the parent query.
   */
  public function __construct(
    EntityTypeInterface $entity_type,
    EntityTypeBundleInfoInterface $bundle_info,
    EventDispatcherInterface $event_dispatcher,
    AccountInterface $current_user,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountSwitcherInterface $accountSwitcher,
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
      $container->get('account_switcher'),
    );
  }

  /**
   * The entity type of the parent, which has a query access handler.
   */
  abstract protected function parentType(): string;

  /**
   * The field that references the parent.
   */
  abstract protected function parentField(): string;

  /**
   * {@inheritdoc}
   */
  public function buildConditions($operation, AccountInterface $account): ConditionGroup {
    $conditions = new ConditionGroup('AND');
    $conditions->addCacheContexts(['user', 'user.permissions']);
    if ($operation !== 'view') {
      return $conditions->alwaysFalse();
    }

    $this->accountSwitcher->switchTo($account);
    try {
      $parent_ids = $this->entityTypeManager->getStorage($this->parentType())
        ->getQuery()
        ->accessCheck(TRUE)
        ->execute();
      $parent_handler = $this->entityTypeManager->getHandler($this->parentType(), 'query_access');
      assert($parent_handler instanceof QueryAccessHandlerInterface);
      $parent_conditions = $parent_handler->getConditions('view', $account);
    }
    finally {
      $this->accountSwitcher->switchBack();
    }

    $conditions->addCacheableDependency($parent_conditions);
    // shortcut: parent IDs are materialized; use a subquery for large sets.
    if ($parent_ids === [] || $parent_conditions->isAlwaysFalse()) {
      return $conditions->alwaysFalse();
    }
    $conditions->addCondition($this->parentField(), array_values($parent_ids));
    return $conditions;
  }

}
