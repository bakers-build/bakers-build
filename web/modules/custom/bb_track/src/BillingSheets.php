<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Access\BbGroupScopedAccount;
use Drupal\bb_core\Access\BbRankCapabilityInterface;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Entity\Worklog;

/**
 * Billing sheets: who manages them, how they are made and changed.
 *
 * Writes check no permission: tools and pages call mayManage() first.
 */
final class BillingSheets {

  /**
   * Constructs the billing sheet service.
   */
  public function __construct(
    private readonly BbRankCapabilityInterface $capability,
    private readonly bool $superUserEnabled,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly WorkTimeMutation $mutation,
    private readonly AccountInterface $currentUser,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $configFactory,
  ) {
  }

  /**
   * Whether the user manages billing sheets of the workspace.
   *
   * The check of the Insights billing report route: the workspace overview
   * permission, answered inside that workspace only.
   */
  public function mayManage(AccountInterface $user, BbWorkspaceInterface $workspace): bool {
    // Drupal's uid-1 policy is a site-wide grant the scoped account omits.
    $scoped = $this->superUserEnabled && (int) $user->id() === 1
      ? $user
      : new BbGroupScopedAccount($user, [$workspace], $this->capability);
    return $scoped->hasPermission('view bakers figure workspace_overview');
  }

  /**
   * Creates a draft of the account's open worklogs in the inclusive period.
   *
   * Callers check mayManage() first; this method checks no permission.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The billing account.
   * @param string $from
   *   First day, YYYY-MM-DD.
   * @param string $to
   *   Last day, YYYY-MM-DD.
   * @param list<string>|null $worklogUuids
   *   Exactly these open worklogs, or NULL for all open ones.
   * @param string|null $note
   *   The note.
   *
   * @throws \InvalidArgumentException
   *   When refused; nothing is saved then.
   */
  public function create(Account $account, string $from, string $to, ?array $worklogUuids, ?string $note): BillingSheet {
    self::checkPeriod($from, $to);
    self::checkNote($note);
    return $this->mutation->run('account:' . $account->id(), function () use ($account, $from, $to, $worklogUuids, $note): BillingSheet {
      $account = $this->entityTypeManager->getStorage('bb_track_account')->loadUnchanged($account->id());
      assert($account instanceof Account);
      if ($account->get('billing_type')->value === 'non_billable') {
        throw new \InvalidArgumentException('A non-billable account has no billing sheets.');
      }
      if (!$account->get('active')->value) {
        throw new \InvalidArgumentException('An archived account gets no billing sheet.');
      }
      $open = $this->openWorklogIds((int) $account->id(), $from, $to);
      $ids = $worklogUuids === NULL ? $open : $this->idsAmong($worklogUuids, $open, 'Worklog %s is not open in this account and period.');
      if ($ids === []) {
        throw new \InvalidArgumentException('No open worklog in this account and period.');
      }
      $sheet = $this->newSheet($account, $from, $to, $note);
      $this->link($ids, (int) $sheet->id(), fn(array $ids): bool => !array_diff($ids, $this->openWorklogIds((int) $account->id(), $from, $to)));
      return $sheet;
    });
  }

  /**
   * Adds open worklogs to a draft, removes its own, sets the note.
   *
   * Callers check mayManage() first; this method checks no permission.
   *
   * @param \Drupal\bb_track\Entity\BillingSheet $sheet
   *   The sheet.
   * @param list<string> $add
   *   UUIDs of open worklogs of the account and period.
   * @param list<string> $remove
   *   UUIDs of worklogs on this sheet.
   * @param string|null $note
   *   The new note; NULL leaves it.
   *
   * @throws \InvalidArgumentException
   *   When refused; nothing is saved then.
   */
  public function update(BillingSheet $sheet, array $add, array $remove, ?string $note): BillingSheet {
    self::checkNote($note);
    $account_id = (int) $sheet->get('account_id')->target_id;
    return $this->mutation->run('account:' . $account_id, function () use ($sheet, $account_id, $add, $remove, $note): BillingSheet {
      $sheet = $this->entityTypeManager->getStorage('bb_track_billing_sheet')->loadUnchanged($sheet->id());
      assert($sheet instanceof BillingSheet);
      if ($sheet->get('state')->value !== 'draft') {
        throw new \InvalidArgumentException('Only a draft billing sheet changes.');
      }
      $from = (string) $sheet->get('period_from')->value;
      $to = (string) $sheet->get('period_to')->value;
      $open = fn(array $ids): bool => !array_diff($ids, $this->openWorklogIds($account_id, $from, $to));
      $own = fn(array $ids): bool => !array_diff($ids, $this->memberIds($sheet));
      $add_ids = $this->idsAmong($add, $this->openWorklogIds($account_id, $from, $to), 'Worklog %s is not open in this account and period.');
      $remove_ids = $this->idsAmong($remove, $this->memberIds($sheet), 'Worklog %s is not on this billing sheet.');
      $this->link($add_ids, (int) $sheet->id(), $open);
      $this->link($remove_ids, NULL, $own);
      if ($note !== NULL) {
        $sheet->set('note', $note)->save();
      }
      return $sheet;
    });
  }

  /**
   * Open worklogs of the account in the inclusive period, by id.
   *
   * Open: recorded, not voided, on no sheet. Writers call it inside the
   * account lock.
   *
   * @return list<int>
   *   The worklog ids.
   */
  public function openWorklogIds(int $account, string $from, string $to): array {
    self::checkPeriod($from, $to);
    $ids = $this->entityTypeManager->getStorage('bb_track_worklog')->getQuery()->accessCheck(FALSE)
      ->condition('account_id', $account)
      ->condition('state', 'recorded')
      ->condition('voided', 0)
      ->notExists('billing_sheet_id')
      ->condition('work_date', [$from, $to], 'BETWEEN')
      ->sort('id')->execute();
    return array_map('intval', array_values($ids));
  }

  /**
   * Saves the numbered draft under the workspace number lock.
   */
  private function newSheet(Account $account, string $from, string $to, ?string $note): BillingSheet {
    $project = $account->get('project_id')->entity;
    $workspace = $project instanceof BbProjectInterface ? $project->getGroup()?->getWorkspace() : NULL;
    if (!$workspace instanceof BbWorkspaceInterface) {
      throw new \InvalidArgumentException('The account belongs to no workspace.');
    }
    return $this->mutation->run('billing-number:' . $workspace->id(), function () use ($account, $workspace, $from, $to, $note): BillingSheet {
      $created = $this->time->getRequestTime();
      $timezone = new \DateTimeZone($this->configFactory->get('system.date')->get('timezone.default') ?: 'UTC');
      $year = (int) (new \DateTimeImmutable('@' . $created))->setTimezone($timezone)->format('Y');
      $storage = $this->entityTypeManager->getStorage('bb_track_billing_sheet');
      $max = $storage->getAggregateQuery()->accessCheck(FALSE)
        ->condition('workspace_id', $workspace->id())
        ->condition('number', sprintf('BS-%d-', $year), 'STARTS_WITH')
        ->aggregate('sequence', 'MAX')->execute();
      $sequence = (int) ($max[0]['sequence_max'] ?? 0) + 1;
      $sheet = $storage->create([
        'workspace_id' => $workspace->id(),
        'account_id' => $account->id(),
        'number' => sprintf('BS-%d-%04d', $year, $sequence),
        'sequence' => $sequence,
        'period_from' => $from,
        'period_to' => $to,
        'note' => $note,
        'created' => $created,
        'owner_user_id' => $this->currentUser->id(),
      ]);
      assert($sheet instanceof BillingSheet);
      $sheet->save();
      return $sheet;
    });
  }

  /**
   * Sets billing_sheet_id on the worklogs under their owner locks, sorted.
   *
   * @param list<int> $ids
   *   The worklogs.
   * @param int|null $sheet_id
   *   The sheet, or NULL to clear.
   * @param callable(list<int>): bool $still_valid
   *   Rechecks the ids once the owner locks are held.
   */
  private function link(array $ids, ?int $sheet_id, callable $still_valid): void {
    if ($ids === []) {
      return;
    }
    $storage = $this->entityTypeManager->getStorage('bb_track_worklog');
    $owners = [];
    foreach ($storage->loadMultiple($ids) as $entry) {
      if ($entry instanceof Worklog) {
        $owners[(int) $entry->getOwnerId()] = TRUE;
      }
    }
    ksort($owners);
    $owners = array_keys($owners);
    $write = function () use ($storage, $ids, $sheet_id, $still_valid): void {
      // A worklog edit holds only its owner lock; recheck now that we do.
      $storage->resetCache($ids);
      if (!$still_valid($ids)) {
        throw new \RuntimeException('Time data is being changed. Refresh and retry.');
      }
      foreach ($storage->loadMultiple($ids) as $entry) {
        assert($entry instanceof Worklog);
        $entry->set('billing_sheet_id', $sheet_id);
        $entry->billingTransition = TRUE;
        $entry->save();
      }
    };
    foreach (array_reverse($owners) as $owner) {
      $inner = $write;
      $write = fn() => $this->mutation->run('owner:' . $owner, $inner);
    }
    $write();
  }

  /**
   * The worklog ids on the sheet.
   *
   * @return list<int>
   *   The ids.
   */
  private function memberIds(BillingSheet $sheet): array {
    $ids = $this->entityTypeManager->getStorage('bb_track_worklog')->getQuery()->accessCheck(FALSE)
      ->condition('billing_sheet_id', $sheet->id())->sort('id')->execute();
    return array_map('intval', array_values($ids));
  }

  /**
   * Maps worklog UUIDs to ids, each of which must be allowed.
   *
   * @param list<string> $uuids
   *   The UUIDs.
   * @param list<int> $allowed
   *   The allowed ids.
   * @param string $message
   *   The refusal, with %s for the UUID.
   *
   * @return list<int>
   *   The ids.
   */
  private function idsAmong(array $uuids, array $allowed, string $message): array {
    $ids = [];
    $entries = $uuids === [] ? [] : $this->entityTypeManager->getStorage('bb_track_worklog')->loadByProperties(['uuid' => $uuids]);
    foreach ($entries as $entry) {
      $ids[$entry->uuid()] = (int) $entry->id();
    }
    foreach ($uuids as $uuid) {
      if (!in_array($ids[$uuid] ?? NULL, $allowed, TRUE)) {
        throw new \InvalidArgumentException(sprintf($message, $uuid));
      }
    }
    return array_values(array_unique(array_map(static fn(string $uuid): int => $ids[$uuid], $uuids)));
  }

  /**
   * Refuses a period that is not two real dates in order.
   */
  private static function checkPeriod(string $from, string $to): void {
    foreach ([$from, $to] as $date) {
      $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
      if (!$parsed || $parsed->format('Y-m-d') !== $date) {
        throw new \InvalidArgumentException('Billing sheet periods are dates as YYYY-MM-DD.');
      }
    }
    if ($from > $to) {
      throw new \InvalidArgumentException('The period start is after its end.');
    }
  }

  /**
   * Refuses a note over the field's limit, which saves do not validate.
   */
  private static function checkNote(?string $note): void {
    if ($note !== NULL && mb_strlen($note) > 2000) {
      throw new \InvalidArgumentException('The note is longer than 2000 characters.');
    }
  }

}
