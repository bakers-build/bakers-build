<?php

declare(strict_types=1);

namespace Drupal\bb_track\Plugin\tool\Tool;

use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_track\BillingSheets;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\tool\ExecutableResult;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Resolves sheets and accounts the caller manages; anything else is not found.
 */
trait BillingSheetToolTrait {

  /**
   * The billing sheet service.
   */
  protected BillingSheets $sheets;

  /**
   * Resolves UUIDs.
   */
  protected EntityRepositoryInterface $repository;

  /**
   * Loads entities.
   */
  protected EntityTypeManagerInterface $entities;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    // ToolBase's constructor is final, so the services are set here.
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->sheets = $container->get('bb_track.billing_sheets');
    $instance->repository = $container->get('entity.repository');
    $instance->entities = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * Loads a sheet the caller manages.
   *
   * @throws \InvalidArgumentException
   *   "Billing sheet not found." for an unknown or unmanaged sheet alike.
   */
  private function managedSheet(mixed $uuid): BillingSheet {
    $sheet = is_string($uuid) && Uuid::isValid($uuid) ? $this->repository->loadEntityByUuid('bb_track_billing_sheet', $uuid) : NULL;
    $workspace = $sheet instanceof BillingSheet ? $sheet->get('workspace_id')->entity : NULL;
    if (!$sheet instanceof BillingSheet || !$workspace instanceof BbWorkspaceInterface || !$this->sheets->mayManage($this->currentUser, $workspace)) {
      throw new \InvalidArgumentException('Billing sheet not found.');
    }
    return $sheet;
  }

  /**
   * Loads an account whose workspace the caller manages.
   *
   * @throws \InvalidArgumentException
   *   "Billing account not found." for an unknown or unmanaged account alike.
   */
  private function managedAccount(mixed $uuid): Account {
    $account = is_string($uuid) && Uuid::isValid($uuid) ? $this->repository->loadEntityByUuid('bb_track_account', $uuid) : NULL;
    $workspace = $account instanceof Account ? $this->workspaceOf($account) : NULL;
    if (!$account instanceof Account || !$workspace || !$this->sheets->mayManage($this->currentUser, $workspace)) {
      throw new \InvalidArgumentException('Billing account not found.');
    }
    return $account;
  }

  /**
   * The workspace of the account's project.
   */
  private function workspaceOf(Account $account): ?BbWorkspaceInterface {
    $project = $account->get('project_id')->entity;
    return $project instanceof BbProjectInterface ? $project->getGroup()?->getWorkspace() : NULL;
  }

  /**
   * Runs a service call; its domain refusals become the tool's error.
   *
   * @throws \InvalidArgumentException
   */
  private function refusable(callable $call): mixed {
    try {
      return $call();
    }
    catch (\DomainException $error) {
      throw new \InvalidArgumentException($error->getMessage(), 0, $error);
    }
  }

  /**
   * The success result carrying the sheet's read payload.
   */
  private function sheetResult(BillingSheet $sheet, TranslatableMarkup $message): ExecutableResult {
    return ExecutableResult::success($message, ['sheet' => $this->sheets->read($sheet)]);
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // Management depends on the workspace; doExecute() asks mayManage().
    $access = AccessResult::allowedIf($account->isAuthenticated())->cachePerUser();
    return $return_as_object ? $access : $access->isAllowed();
  }

}
