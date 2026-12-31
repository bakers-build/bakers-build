<?php

declare(strict_types=1);

namespace Drupal\bb_core\Workspace\Transfer;

use Drupal\Component\Utility\Environment;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\bb_core\Access\BbWorkspaceReadScopeInterface;
use Drupal\bb_core\Access\WorkspaceResolver;
use Drupal\bb_core\Access\WorkspaceResolverInterface;
use Drupal\bb_core\Claim\ProjectChangesInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\search_api\Plugin\search_api\datasource\ContentEntityTrackingManager;

/**
 * Moves everything of one workspace into another the actor owns.
 *
 * All steps run in one transaction; any failure rolls every write back and
 * runs the steps' rollback callbacks. Steps write scope columns directly, so
 * no entity hook fires: no activity, notification, webhook or run reaction.
 * Caches, the read scope, the ticket search index and the change log are
 * brought up to date after the commit.
 */
final class WorkspaceTransfer {

  use StringTranslationTrait;

  private const string LOCK = 'bb_core_workspace_transfer';

  /**
   * The steps, in the order they run.
   *
   * @var list<\Drupal\bb_core\Workspace\Transfer\WorkspaceTransferStepInterface>
   */
  private array $steps;

  /**
   * Constructs the transfer service.
   *
   * @param iterable<\Drupal\bb_core\Workspace\Transfer\WorkspaceTransferStepInterface> $steps
   *   The tagged steps, highest priority first.
   * @param \Drupal\Core\Database\Connection $database
   *   The database the steps write to.
   * @param \Drupal\Core\Lock\LockBackendInterface $lock
   *   Keeps two transfers from running at once.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Cache\CacheTagsInvalidatorInterface $cacheTagsInvalidator
   *   Invalidates the tags of everything moved.
   * @param \Drupal\bb_core\Access\BbWorkspaceReadScopeInterface $readScope
   *   The read scope, reset after the commit.
   * @param \Drupal\bb_core\Access\WorkspaceResolverInterface $workspaceResolver
   *   The workspace resolver, whose memo is reset after the commit.
   * @param \Drupal\search_api\Plugin\search_api\datasource\ContentEntityTrackingManager|null $tracking
   *   Queues moved tickets for the search index; absent without Search API.
   * @param \Drupal\bb_core\Claim\ProjectChangesInterface|null $changes
   *   Learns of everything moved, which no entity hook tells.
   */
  public function __construct(
    iterable $steps,
    private readonly Connection $database,
    private readonly LockBackendInterface $lock,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private readonly BbWorkspaceReadScopeInterface $readScope,
    private readonly WorkspaceResolverInterface $workspaceResolver,
    private readonly ?ContentEntityTrackingManager $tracking = NULL,
    private readonly ?ProjectChangesInterface $changes = NULL,
  ) {
    $this->steps = [];
    foreach ($steps as $step) {
      $this->steps[] = $step;
    }
  }

  /**
   * What a transfer would move, refuse and warn about; writes nothing.
   */
  public function preview(BbWorkspaceInterface $source, BbWorkspaceInterface $target, AccountInterface $actor): TransferInventory {
    $inventory = new TransferInventory();
    if ((int) $source->id() === (int) $target->id()) {
      return $inventory->refuse($this->t('A workspace cannot be transferred into itself.'));
    }
    if (!$this->owns($actor, $source) || !$this->owns($actor, $target)) {
      return $inventory->refuse($this->t('You must own both workspaces.'));
    }
    foreach ($this->steps as $step) {
      $inventory->merge($step->inventory($source, $target));
    }
    $inventory->warn($this->t('Addresses under /%slug/ stop working; they do not redirect to the target.', ['%slug' => $source->getSlug()]));
    $inventory->warn($this->t('A runner configured with the workspace %name or its id fails to register until it names the target instead.', ['%name' => $source->label()]));
    return $inventory;
  }

  /**
   * The workspaces the actor may transfer the source into, by id.
   *
   * @return array<int, string>
   *   Labels keyed by workspace id: the actor's other owned workspaces.
   */
  public function targets(BbWorkspaceInterface $source, AccountInterface $actor): array {
    $storage = $this->entityTypeManager->getStorage('bb_workspace');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('owner_user_id', (int) $actor->id())
      ->condition('id', (int) $source->id(), '<>')
      ->sort('name')
      ->execute();
    $targets = [];
    foreach ($storage->loadMultiple($ids) as $workspace) {
      $targets[(int) $workspace->id()] = (string) $workspace->label();
    }
    return $targets;
  }

  /**
   * Runs the transfer.
   *
   * @throws \Drupal\bb_core\Workspace\Transfer\WorkspaceTransferRefused
   *   When the preview refuses it, or another transfer is running.
   * @throws \Throwable
   *   A step's failure, after everything was rolled back.
   */
  public function transfer(BbWorkspaceInterface $source, BbWorkspaceInterface $target, AccountInterface $actor): TransferInventory {
    // A large workspace moves many rows and run-log files.
    Environment::setTimeLimit(600);
    if (!$this->lock->acquire(self::LOCK, 600.0)) {
      throw new WorkspaceTransferRefused('Another workspace transfer is running. Try again in a moment.');
    }
    try {
      $inventory = $this->preview($source, $target, $actor);
      if ($inventory->refusals() !== []) {
        throw new WorkspaceTransferRefused(implode(' ', $inventory->refusals()));
      }
      $context = new TransferContext($source, $target, $actor);
      $this->run($context);
      $this->refresh($context);
      $context->committed();
      return $inventory;
    }
    finally {
      $this->lock->release(self::LOCK);
    }
  }

  /**
   * Runs every step in one transaction.
   */
  private function run(TransferContext $context): void {
    $transaction = $this->database->startTransaction();
    try {
      foreach ($this->steps as $step) {
        $step->apply($context);
      }
    }
    catch (\Throwable $error) {
      $transaction->rollBack();
      unset($transaction);
      $this->resetTouched($context);
      $context->rolledBack();
      throw $error;
    }
    // Commits.
    unset($transaction);
  }

  /**
   * Drops stale caches, reports what moved and reindexes the moved tickets.
   */
  private function refresh(TransferContext $context): void {
    $this->resetTouched($context);
    $tags = ['og_membership_list', 'bb_workspace_list'];
    foreach ([$context->source, $context->target] as $workspace) {
      $tags = [...$tags, ...$workspace->getCacheTagsToInvalidate()];
    }
    foreach ($context->touched() as $type => $ids) {
      $tags[] = $type . '_list';
      foreach ($ids as $id) {
        $tags[] = $type . ':' . $id;
      }
      $this->changes?->changed($type, $ids);
    }
    $this->cacheTagsInvalidator->invalidateTags(array_values(array_unique($tags)));
    $this->readScope->reset();
    if ($this->workspaceResolver instanceof WorkspaceResolver) {
      $this->workspaceResolver->reset();
    }
    if ($this->tracking !== NULL) {
      $storage = $this->entityTypeManager->getStorage('bb_ticket');
      // In chunks, so a large workspace does not hold every ticket at once.
      foreach (array_chunk($context->movedTicketIds, 50) as $ids) {
        foreach ($storage->loadMultiple($ids) as $ticket) {
          if ($ticket instanceof ContentEntityInterface) {
            $this->tracking->trackEntityChange($ticket);
          }
        }
        $storage->resetCache($ids);
      }
    }
  }

  /**
   * Resets the static caches of every entity a step wrote past its storage.
   */
  private function resetTouched(TransferContext $context): void {
    foreach ($context->touched() as $type => $ids) {
      $this->entityTypeManager->getStorage($type)->resetCache($ids);
    }
  }

  /**
   * Whether the account owns the workspace.
   */
  private function owns(AccountInterface $actor, BbWorkspaceInterface $workspace): bool {
    return (int) $actor->id() !== 0 && (int) $workspace->get('owner_user_id')->target_id === (int) $actor->id();
  }

}
