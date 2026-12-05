<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\WorkspaceTransfer;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Workspace\Transfer\TransferContext;
use Drupal\bb_core\Workspace\Transfer\TransferInventory;
use Drupal\bb_core\Workspace\Transfer\WorkspaceTransferStepInterface;
use Drupal\user\UserInterface;

/**
 * Rebinds the source's service accounts to the target.
 *
 * Runs before the member step, so the account's workspace membership is
 * already in the target when members are merged.
 */
final class ServiceAccountStep implements WorkspaceTransferStepInterface {

  use StringTranslationTrait;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ServiceAccountManager $serviceAccountManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function inventory(BbWorkspaceInterface $source, BbWorkspaceInterface $target): TransferInventory {
    $inventory = new TransferInventory();
    $accounts = $this->accounts($source);
    $inventory->count((string) $this->t('Service accounts'), count($accounts));
    foreach ($accounts as $account) {
      $inventory->warn($this->t('The service account %name moves; its rank and keys now apply in the target workspace.', ['%name' => $account->getAccountName()]));
    }
    return $inventory;
  }

  /**
   * {@inheritdoc}
   */
  public function apply(TransferContext $context): void {
    $accounts = $this->accounts($context->source);
    foreach ($accounts as $account) {
      $this->serviceAccountManager->rebind($account, $context->target);
    }
    $context->touch('user', array_keys($accounts));
  }

  /**
   * The service accounts bound to a workspace.
   *
   * @return array<int, \Drupal\user\UserInterface>
   *   The accounts, keyed by id.
   */
  private function accounts(BbWorkspaceInterface $workspace): array {
    $accounts = $this->entityTypeManager->getStorage('user')->loadByProperties([ServiceAccountManager::MARKER_FIELD => $workspace->id()]);
    return array_filter($accounts, fn($account) => $account instanceof UserInterface);
  }

}
