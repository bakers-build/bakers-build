<?php

declare(strict_types=1);

namespace Drupal\bb_track\Plugin\tool\Tool;

use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Plugin\tool\Tool\ProjectInputTrait;
use Drupal\bb_track\AccountFees;
use Drupal\bb_track\AccountFigures;
use Drupal\bb_track\AccountValidation;
use Drupal\bb_track\Entity\Account;
use Drupal\tool\ExecutableResult;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Resolves billing accounts whose prices the caller may see, and their output.
 */
trait BillingAccountToolTrait {

  use ProjectInputTrait;
  use BillingSheetToolTrait {
    create as sheetToolCreate;
  }

  /**
   * Writes fees and releases.
   */
  protected AccountFees $fees;

  /**
   * Calculates an account's figures.
   */
  protected AccountFigures $figures;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = static::sheetToolCreate($container, $configuration, $plugin_id, $plugin_definition);
    $instance->fees = $container->get('bb_track.account_fees');
    $instance->figures = $container->get('bb_track.account_figures');
    return $instance;
  }

  /**
   * Loads entities, for ProjectInputTrait.
   */
  protected function entities(): EntityTypeManagerInterface {
    return $this->entities;
  }

  /**
   * Loads an account the caller may edit, or else only read as told.
   *
   * @throws \InvalidArgumentException
   *   "Billing account not found." for an unknown or closed account alike.
   */
  private function pricedAccount(mixed $uuid, bool $write): Account {
    $account = is_string($uuid) && Uuid::isValid($uuid) ? $this->repository->loadEntityByUuid('bb_track_account', $uuid) : NULL;
    $project = $account instanceof Account ? $account->get('project_id')->entity : NULL;
    if (!$account instanceof Account || !$project instanceof BbProjectInterface || !$this->seesPrices($project, $write)) {
      throw new \InvalidArgumentException('Billing account not found.');
    }
    return $account;
  }

  /**
   * Project editors read and write prices; billing managers read them.
   */
  private function seesPrices(BbProjectInterface $project, bool $write): bool {
    $workspace = $project->getGroup()?->getWorkspace();
    return $project->access('update', $this->currentUser)
      || (!$write && $workspace instanceof BbWorkspaceInterface && $this->sheets->mayManage($this->currentUser, $workspace));
  }

  /**
   * The success result carrying the account as it is stored now.
   */
  private function accountResult(Account $account, TranslatableMarkup $message): ExecutableResult {
    $stored = $this->entities->getStorage('bb_track_account')->loadUnchanged($account->id());
    assert($stored instanceof Account);
    return ExecutableResult::success($message, ['account' => $this->accountOutput($stored)]);
  }

  /**
   * The account's terms, figures and fees.
   *
   * @return array<string, mixed>
   *   The output.
   */
  private function accountOutput(Account $account): array {
    $figures = $this->figures->read($account);
    $project = $account->get('project_id')->entity;
    return [
      'uuid' => $account->uuid(),
      'name' => $account->label(),
      'external_id' => $account->get('external_id')->value,
      'active' => (bool) $account->get('active')->value,
      'project' => ['uuid' => $project?->uuid(), 'name' => $project?->label()],
    ] + AccountValidation::termsOf($account) + [
      'unit' => $figures['unit'],
      'rate' => $figures['rate'],
      'total' => $figures['total'],
      'fees' => $figures['parts'],
    ];
  }

}
