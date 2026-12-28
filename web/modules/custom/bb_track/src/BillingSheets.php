<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Access\BbGroupScopedAccount;
use Drupal\bb_core\Access\BbRankCapabilityInterface;
use Drupal\bb_core\Access\BbWorkspaceReadScopeInterface;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Entity\Worklog;

/**
 * Billing sheets: who manages them, how they are made, read, billed, voided.
 *
 * Writes check no permission: tools and pages call mayManage() first.
 *
 * One class by design: all billing sheet locks and rules in one place.
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 * @SuppressWarnings("PHPMD.TooManyMethods")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final class BillingSheets {

  /**
   * Constructs the billing sheet service.
   *
   * @SuppressWarnings("PHPMD.ExcessiveParameterList")
   */
  public function __construct(
    private readonly BbRankCapabilityInterface $capability,
    private readonly bool $superUserEnabled,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly WorkTimeMutation $mutation,
    private readonly AccountInterface $currentUser,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly AccountFees $fees,
    private readonly AccountFigures $figures,
    private readonly BbWorkspaceReadScopeInterface $readScope,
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
   * Creates a draft of open worklogs in the inclusive period and of fees.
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
   * @param list<string> $fees
   *   Keys of due fees, as AccountFees names them.
   *
   * @throws \InvalidArgumentException
   *   When refused; nothing is saved then.
   */
  public function create(Account $account, string $from, string $to, ?array $worklogUuids, ?string $note, array $fees = []): BillingSheet {
    self::checkPeriod($from, $to);
    self::checkNote($note);
    return $this->mutation->run('account:' . $account->id(), function () use ($account, $from, $to, $worklogUuids, $note, $fees): BillingSheet {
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
      $fees = $this->dueFees($account, $fees);
      if ($ids === [] && $fees === []) {
        throw new \InvalidArgumentException('No open worklog in this account and period.');
      }
      $sheet = $this->newSheet($account, $from, $to, $note, $fees);
      $this->link($ids, (int) $sheet->id(), fn(array $ids): bool => !array_diff($ids, $this->openWorklogIds((int) $account->id(), $from, $to)));
      return $sheet;
    });
  }

  /**
   * Adds open worklogs and due fees to a draft, removes its own, sets the note.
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
   * @param list<string> $addFees
   *   Keys of due fees of the account.
   * @param list<string> $removeFees
   *   Keys of fees on this sheet.
   *
   * @throws \InvalidArgumentException
   *   When refused; nothing is saved then.
   */
  public function update(BillingSheet $sheet, array $add, array $remove, ?string $note, array $addFees = [], array $removeFees = []): BillingSheet {
    self::checkNote($note);
    $account_id = (int) $sheet->get('account_id')->target_id;
    return $this->mutation->run('account:' . $account_id, function () use ($sheet, $account_id, $add, $remove, $note, $addFees, $removeFees): BillingSheet {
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
      $account = $this->entityTypeManager->getStorage('bb_track_account')->loadUnchanged($account_id);
      assert($account instanceof Account);
      $fees = array_column($sheet->get('fees')->getValue(), 'value');
      foreach (array_diff($removeFees, $fees) as $key) {
        throw new \InvalidArgumentException(sprintf('Fee %s is not on this billing sheet.', $key));
      }
      $changed = [...array_diff($fees, $removeFees), ...$this->dueFees($account, $addFees)];
      $this->link($add_ids, (int) $sheet->id(), $open);
      $this->link($remove_ids, NULL, $own);
      if ($note !== NULL || $changed !== $fees) {
        $sheet->set('note', $note ?? $sheet->get('note')->value)->set('fees', $changed)->save();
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
    return $this->openIds($account, 'id', $from, $to);
  }

  /**
   * What can go on a new sheet of the account, NULL when nothing can.
   *
   * Less than what is ready to bill: that also counts drafts and approved
   * time. A fixed fee needs a free fee, since a sheet without one is never
   * billed.
   *
   * @return array{from: string, to: string, fees: array<string, array<string, mixed>>}|null
   *   The period, and the free due fees as AccountFees::fees() returns them:
   *   the due months of a monthly fee, else the first to the last open day,
   *   else the current month.
   */
  public function proposal(Account $account): ?array {
    $type = $account->get('billing_type')->value;
    if (!$account->get('active')->value || $type === 'non_billable') {
      return NULL;
    }
    $fees = array_filter($this->fees->fees($account), static fn (array $fee): bool => $fee['due'] && $fee['sheet'] === NULL);
    if ($type === 'fixed_fee' && $fees === []) {
      return NULL;
    }
    $monthly = str_starts_with((string) array_key_first($fees), 'month:');
    if (!$monthly) {
      $ids = $this->openIds((int) $account->id(), 'work_date');
      if ($ids !== []) {
        return ['from' => $this->day($ids[0]), 'to' => $this->day($ids[count($ids) - 1]), 'fees' => $fees];
      }
      if ($fees === []) {
        return NULL;
      }
    }
    $months = $monthly ? array_column($fees, 'label') : [$this->fees->currentMonth()];
    return [
      'from' => reset($months) . '-01',
      'to' => (new \DateTimeImmutable(end($months) . '-01'))->format('Y-m-t'),
      'fees' => $fees,
    ];
  }

  /**
   * The work date of a worklog.
   */
  private function day(int $id): string {
    $entry = $this->entityTypeManager->getStorage('bb_track_worklog')->load($id);
    assert($entry instanceof Worklog);
    return (string) $entry->get('work_date')->value;
  }

  /**
   * The account's worklogs a new sheet can take, of any day by default.
   *
   * @return list<int>
   *   The worklog ids.
   */
  private function openIds(int $account, string $sort, string $from = '0001-01-01', string $to = '9999-12-31'): array {
    $ids = $this->entityTypeManager->getStorage('bb_track_worklog')->getQuery()->accessCheck(FALSE)
      ->condition('account_id', $account)
      ->condition('state', 'recorded')
      ->condition('voided', 0)
      ->condition('billing_status', 'open')
      ->condition('work_date', [$from, $to], 'BETWEEN')
      ->sort($sort)
      ->execute();
    return array_map('intval', array_values($ids));
  }

  /**
   * The sheet's header, totals, budget, people with rows, and tickets.
   *
   * A draft reads live from its non-voided worklogs; a billed or voided sheet
   * reads its snapshot with the live state. A draft voided before voiding
   * took a snapshot has none and reads 0. Money in cents, durations in
   * seconds.
   *
   * @return array<string, mixed>
   *   The payload; see the billing sheet task report for its keys.
   */
  public function read(BillingSheet $sheet): array {
    $snapshot = $sheet->get('snapshot')->value;
    if (!$snapshot) {
      return $this->live($sheet);
    }
    $read = json_decode($snapshot, TRUE, flags: JSON_THROW_ON_ERROR);
    $read['state'] = $sheet->get('state')->value;
    // Snapshots from before fees existed have none.
    return $read + ['fees' => []];
  }

  /**
   * Bills a draft: reference, billed, billed_by and the read snapshot.
   *
   * Callers check mayManage() first; this method checks no permission.
   *
   * @throws \InvalidArgumentException
   *   When refused; nothing is saved then.
   */
  public function bill(BillingSheet $sheet, string $reference): BillingSheet {
    $reference = trim($reference);
    if ($reference === '') {
      throw new \InvalidArgumentException('Billing needs the external reference.');
    }
    if (mb_strlen($reference) > 255) {
      throw new \InvalidArgumentException('The external reference is longer than 255 characters.');
    }
    return $this->mutation->run('account:' . $sheet->get('account_id')->target_id, function () use ($sheet, $reference): BillingSheet {
      $sheet = $this->entityTypeManager->getStorage('bb_track_billing_sheet')->loadUnchanged($sheet->id());
      assert($sheet instanceof BillingSheet);
      if ($sheet->get('state')->value !== 'draft') {
        throw new \InvalidArgumentException('Only a draft billing sheet is billed.');
      }
      // Under the owner locks no member changes between snapshot and save.
      return $this->underOwnerLocks($this->memberIds($sheet), function () use ($sheet, $reference): BillingSheet {
        $sheet->set('state', 'billed')
          ->set('external_reference', $reference)
          ->set('billed', $this->time->getRequestTime())
          ->set('billed_by', $this->currentUser->id());
        $read = $this->live($sheet);
        if ($read['billing_type'] === 'non_billable') {
          throw new \InvalidArgumentException('A non-billable account has no billing sheets. Void this draft.');
        }
        if ($read['billing_type'] === 'fixed_fee' && $read['fees'] === []) {
          throw new \InvalidArgumentException('A fixed-fee billing sheet is billed with at least one fee.');
        }
        if ($read['persons'] === [] && $read['fees'] === []) {
          throw new \InvalidArgumentException('A billing sheet with no worklog is not billed.');
        }
        // Before the sheet save: the guard lets members of a draft change.
        $this->mark($this->memberIds($sheet), (int) $sheet->id(), 'billed');
        $sheet->set('snapshot', json_encode($read, JSON_THROW_ON_ERROR))->save();
        return $sheet;
      });
    });
  }

  /**
   * Voids a draft or billed sheet; its worklogs and fees become open again.
   *
   * The keys stay on the sheet: AccountFees ignores voided sheets. A draft
   * gets its snapshot here, so it keeps the hours and amount it had.
   *
   * Callers check mayManage() first; this method checks no permission.
   *
   * @throws \InvalidArgumentException
   *   When the sheet is already voided.
   */
  public function void(BillingSheet $sheet): BillingSheet {
    return $this->mutation->run('account:' . $sheet->get('account_id')->target_id, function () use ($sheet): BillingSheet {
      $sheet = $this->entityTypeManager->getStorage('bb_track_billing_sheet')->loadUnchanged($sheet->id());
      assert($sheet instanceof BillingSheet);
      if ($sheet->get('state')->value === 'voided') {
        throw new \InvalidArgumentException('The billing sheet is already voided.');
      }
      $ids = $this->memberIds($sheet);
      return $this->underOwnerLocks($ids, function () use ($sheet, $ids): BillingSheet {
        // A worklog edit holds only its owner lock; recheck now that we do.
        if (array_diff($ids, $this->memberIds($sheet))) {
          throw new LockContention();
        }
        $sheet->set('state', 'voided');
        // A draft has none yet: keep what it held before its worklogs go.
        if (!$sheet->get('snapshot')->value) {
          $sheet->set('snapshot', json_encode($this->live($sheet), JSON_THROW_ON_ERROR));
        }
        $this->mark($ids, NULL, 'open');
        $sheet->save();
        return $sheet;
      });
    });
  }

  /**
   * One page of a workspace's sheets, newest first, and their count.
   *
   * Callers check mayManage() first; this method checks no permission.
   *
   * @param array{workspace?: int, project?: int, account?: int, state?: string, year?: int, from?: string, to?: string} $filters
   *   Entity ids; state; the year in the number; from/to keep sheets whose
   *   period overlaps them.
   * @param int $limit
   *   The page size.
   * @param int $offset
   *   The first row.
   *
   * @return array{total: int, rows: list<array<string, mixed>>}
   *   Rows of uuid, number, state, account, project, period_from,
   *   period_to, seconds, amount and external_reference.
   */
  public function list(array $filters, int $limit, int $offset): array {
    $page = $this->page($filters, $limit, $offset);
    return [
      'total' => $page['total'],
      'rows' => array_map(static fn(array $read): array => [
        'uuid' => $read['uuid'],
        'number' => $read['number'],
        'state' => $read['state'],
        'account' => ['uuid' => $read['account']['uuid'], 'name' => $read['account']['name']],
        'project' => $read['project'],
        'period_from' => $read['period_from'],
        'period_to' => $read['period_to'],
        'seconds' => $read['totals']['seconds'],
        'amount' => $read['totals']['amount'],
        'external_reference' => $read['external_reference'],
      ], $page['sheets']),
    ];
  }

  /**
   * The page of list(), each sheet as read() gives it.
   *
   * Callers check mayManage() first; this method checks no permission.
   *
   * @param array{workspace?: int, project?: int, account?: int, state?: string, year?: int, from?: string, to?: string} $filters
   *   The filters of list().
   * @param int $limit
   *   The page size.
   * @param int $offset
   *   The first row.
   *
   * @return array{total: int, sheets: list<array<string, mixed>>}
   *   The count of all matches and the sheets of this page.
   */
  public function page(array $filters, int $limit, int $offset): array {
    if (empty($filters['workspace'])) {
      throw new \InvalidArgumentException('Billing sheets are listed per workspace.');
    }
    $query = $this->scoped($filters['workspace'], $filters['project'] ?? NULL, $filters['account'] ?? NULL);
    if (isset($filters['state'])) {
      $query->condition('state', $filters['state']);
    }
    if (isset($filters['year'])) {
      $query->condition('number', sprintf('BS-%d-', $filters['year']), 'STARTS_WITH');
    }
    if (isset($filters['from'])) {
      $query->condition('period_to', $filters['from'], '>=');
    }
    if (isset($filters['to'])) {
      $query->condition('period_from', $filters['to'], '<=');
    }
    $total = (int) (clone $query)->count()->execute();
    $ids = $query->sort('created', 'DESC')->sort('id', 'DESC')->range($offset, $limit)->execute();
    return ['total' => $total, 'sheets' => $this->readAll((array) $ids)];
  }

  /**
   * What is in draft, was billed in the year and is ready to bill.
   *
   * Drafts count whatever their year, billed sheets by their billing day in
   * the site time zone, voided sheets never. Ready to bill is what
   * AccountFigures says, drafts included.
   *
   * Callers check mayManage() first; this method checks no permission.
   *
   * @return array{draft: array<string, mixed>, billed: array<string, mixed>, ready: array{amount: ?int, unknown: list<string>}}
   *   Each with amount in cents and unknown, the accounts whose amount lacks
   *   a rate; amount is NULL when no amount is known. draft and billed also
   *   hold count and accounts, the names of the accounts.
   */
  public function figures(int $workspace, int $year, ?int $project, ?int $account): array {
    $timezone = $this->siteTimezone();
    $start = (new \DateTimeImmutable($year . '-01-01', $timezone))->getTimestamp();
    $end = (new \DateTimeImmutable(($year + 1) . '-01-01', $timezone))->getTimestamp();
    $accounts = $this->accounts($workspace, $project);
    // Not the sheets of other people's private projects.
    $offered = array_keys($accounts) ?: [0];
    $drafts = $this->scoped($workspace, $project, $account)->condition('state', 'draft')
      ->condition('account_id', $offered, 'IN');
    $billed = $this->scoped($workspace, $project, $account)->condition('state', 'billed')
      ->condition('account_id', $offered, 'IN')
      ->condition('billed', $start, '>=')->condition('billed', $end, '<');
    $ready = [];
    foreach ($accounts as $id => $entity) {
      if ($account === NULL || $account === $id) {
        $total = $this->figures->read($entity)['total'];
        $ready[] = [
          'name' => (string) $entity->label(),
          // Without a rate only open time is unknown; no open time is 0.
          'amount' => $total['ready_amount'] ?? ($total['ready_seconds'] === 0 ? 0 : NULL),
          'rated' => FALSE,
        ];
      }
    }
    $sheets = fn(QueryInterface $query): array => array_map(static fn(array $read): array => [
      'name' => (string) $read['account']['name'],
      'amount' => $read['totals']['amount'],
      // A fixed fee lacks no rate: without a fee the sheet has no amount yet.
      'rated' => $read['billing_type'] === 'fixed_fee',
    ], $this->readAll((array) $query->execute()));
    return [
      'draft' => self::summed($sheets($drafts), TRUE),
      'billed' => self::summed($sheets($billed), TRUE),
      'ready' => self::summed($ready, FALSE),
    ];
  }

  /**
   * The years in the sheets' numbers and the current one, newest first.
   *
   * @return list<int>
   *   The years.
   */
  public function years(int $workspace, ?int $project): array {
    $years = [$this->currentYear()];
    /** @var list<array<string, string>> $numbers */
    $numbers = $this->scoped($workspace, $project, NULL, TRUE)->groupBy('number')->execute();
    foreach ($numbers as $row) {
      if (preg_match('/^BS-(\d{4})-/', $row['number'], $match)) {
        $years[] = (int) $match[1];
      }
    }
    rsort($years);
    return array_values(array_unique($years));
  }

  /**
   * The year new sheets are numbered in: today's, in the site time zone.
   */
  public function currentYear(): int {
    return (int) (new \DateTimeImmutable('@' . $this->time->getRequestTime()))->setTimezone($this->siteTimezone())->format('Y');
  }

  /**
   * The billing accounts of the workspace or its project, by name.
   *
   * Without those of other people's private projects.
   *
   * @return array<int, \Drupal\bb_track\Entity\Account>
   *   The accounts by id.
   */
  public function accounts(int $workspace, ?int $project): array {
    $projects = $this->entityTypeManager->getStorage('bb_project')->getQuery()->accessCheck(FALSE)
      ->condition('group_id.entity.workspace_id', $workspace);
    if ($project !== NULL) {
      $projects->condition('id', $project);
    }
    $this->readScope->excludeOthersPrivateProjects($projects, $this->currentUser);
    $ids = $projects->execute();
    /** @var array<int, \Drupal\bb_track\Entity\Account> $accounts */
    $accounts = $ids === [] ? [] : $this->entityTypeManager->getStorage('bb_track_account')->loadByProperties(['project_id' => array_values($ids)]);
    uasort($accounts, static fn(Account $left, Account $right): int => strnatcasecmp((string) $left->label(), (string) $right->label()));
    return $accounts;
  }

  /**
   * A query of the sheets in a workspace, project and account.
   *
   * @return ($aggregate is true ? \Drupal\Core\Entity\Query\QueryAggregateInterface : \Drupal\Core\Entity\Query\QueryInterface)
   *   The query, without access check.
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  private function scoped(int $workspace, ?int $project, ?int $account, bool $aggregate = FALSE): QueryInterface {
    $storage = $this->entityTypeManager->getStorage('bb_track_billing_sheet');
    $query = ($aggregate ? $storage->getAggregateQuery() : $storage->getQuery())->accessCheck(FALSE)
      ->condition('workspace_id', $workspace);
    if ($project !== NULL) {
      $query->condition('account_id.entity:bb_track_account.project_id', $project);
    }
    if ($account !== NULL) {
      $query->condition('account_id', $account);
    }
    return $query;
  }

  /**
   * The read() of each of these sheets, a draft's without its budget.
   *
   * @param array<int|string> $ids
   *   Sheet ids.
   *
   * @return list<array<string, mixed>>
   *   The payloads.
   */
  private function readAll(array $ids): array {
    $sheets = $this->entityTypeManager->getStorage('bb_track_billing_sheet')->loadMultiple($ids);
    return array_values(array_map(function ($sheet): array {
      assert($sheet instanceof BillingSheet);
      // A draft's budget reads the account's other sheets; no list shows it.
      return $sheet->get('snapshot')->value ? $this->read($sheet) : $this->live($sheet, FALSE);
    }, $sheets));
  }

  /**
   * The sum of the known amounts and the names behind the unknown ones.
   *
   * @param list<array{name: string, amount: ?int, rated: bool}> $rows
   *   The rows; rated says a missing amount is not for lack of a rate.
   * @param bool $counted
   *   Whether to add the count and the account names.
   *
   * @return array{amount: ?int, count?: int, accounts?: list<string>, unknown: list<string>}
   *   The figure.
   */
  private static function summed(array $rows, bool $counted): array {
    $names = static fn(array $rows): array => array_values(array_unique(array_column($rows, 'name')));
    $known = array_filter(array_column($rows, 'amount'), is_int(...));
    $unknown = $names(array_filter($rows, static fn(array $row): bool => $row['amount'] === NULL && !$row['rated']));
    return ['amount' => $known === [] && $unknown !== [] ? NULL : array_sum($known)]
      + ($counted ? ['count' => count($rows), 'accounts' => $names($rows)] : [])
      + ['unknown' => $unknown];
  }

  /**
   * The site time zone, which decides the year of a sheet.
   */
  private function siteTimezone(): \DateTimeZone {
    return new \DateTimeZone($this->configFactory->get('system.date')->get('timezone.default') ?: 'UTC');
  }

  /**
   * The read payload computed from the sheet's non-voided worklogs.
   *
   * @return array<string, mixed>
   *   The payload.
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  private function live(BillingSheet $sheet, bool $with_budget = TRUE): array {
    // Through storage: a reference item keeps the account it loaded first.
    $account = $this->entityTypeManager->getStorage('bb_track_account')->load($sheet->get('account_id')->target_id);
    assert($account instanceof Account);
    $project = $account->get('project_id')->entity;
    $type = (string) $account->get('billing_type')->value;
    // shortcut: currency is EUR, add a currency field when an account bills
    // in another one.
    $rate = $type === 'time_material' ? AccountFigures::cents($account->get('hourly_rate')->value) : NULL;
    $storage = $this->entityTypeManager->getStorage('bb_track_worklog');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('billing_sheet_id', $sheet->id())
      ->condition('voided', 0)
      ->sort('work_date')->sort('id')->execute();
    $persons = [];
    $tickets = [];
    foreach ($storage->loadMultiple($ids) as $entry) {
      assert($entry instanceof Worklog);
      $uid = (int) $entry->getOwnerId();
      $seconds = (int) $entry->get('duration_seconds')->value;
      $ticket = $entry->get('ticket_id')->entity;
      $ticket = $ticket instanceof BbTicketInterface ? $ticket : NULL;
      $persons[$uid] ??= [
        'uid' => $uid,
        'name' => $entry->getOwner()?->getDisplayName(),
        'seconds' => 0,
        'amount' => NULL,
        'rows' => [],
      ];
      $persons[$uid]['seconds'] += $seconds;
      $persons[$uid]['rows'][] = [
        'worklog' => $entry->uuid(),
        'date' => $entry->get('work_date')->value,
        'ticket' => $ticket?->getIdentifier(),
        'ticket_title' => $ticket?->getTitle(),
        'description' => $entry->get('description')->value,
        'seconds' => $seconds,
      ];
      $tickets[(int) $ticket?->id()] ??= [
        'identifier' => $ticket?->getIdentifier(),
        'title' => $ticket?->getTitle(),
        'seconds' => 0,
      ];
      $tickets[(int) $ticket?->id()]['seconds'] += $seconds;
    }
    foreach ($persons as &$person) {
      // Per person, rounded once; hours themselves are never rounded.
      $person['amount'] = AccountFigures::cost($person['seconds'], $rate);
    }
    unset($person);
    usort($persons, static fn(array $a, array $b): int => [$a['name'], $a['uid']] <=> [$b['name'], $b['uid']]);
    usort($tickets, static fn(array $a, array $b): int => (string) $a['identifier'] <=> (string) $b['identifier']);
    $seconds = array_sum(array_column($persons, 'seconds'));
    $fees = $this->sheetFees($sheet, $account);
    $amount = match (TRUE) {
      $fees !== [] => array_sum(array_column($fees, 'amount')),
      $rate !== NULL => array_sum(array_column($persons, 'amount')),
      default => NULL,
    };
    $user = static fn($user): ?array => $user instanceof AccountInterface
      ? ['uid' => (int) $user->id(), 'name' => $user->getDisplayName()]
      : NULL;
    return [
      'uuid' => $sheet->uuid(),
      'number' => $sheet->get('number')->value,
      'state' => $sheet->get('state')->value,
      'external_reference' => $sheet->get('external_reference')->value,
      'account' => [
        'uuid' => $account->uuid(),
        'name' => $account->label(),
        'external_id' => $account->get('external_id')->value,
      ],
      'project' => $project instanceof BbProjectInterface ? ['uuid' => $project->uuid(), 'name' => $project->label()] : NULL,
      'billing_type' => $type,
      'period_from' => $sheet->get('period_from')->value,
      'period_to' => $sheet->get('period_to')->value,
      'note' => $sheet->get('note')->value,
      'created' => (int) $sheet->get('created')->value,
      'created_by' => $user($sheet->getOwner()),
      'billed' => $sheet->get('billed')->isEmpty() ? NULL : (int) $sheet->get('billed')->value,
      'billed_by' => $user($sheet->get('billed_by')->entity),
      'totals' => [
        'seconds' => $seconds,
        'people' => count($persons),
        'tickets' => count(array_filter(array_column($tickets, 'identifier'), 'is_string')),
        'rate' => $rate,
        'amount' => $amount,
        'billing_type' => $type,
      ],
      'budget' => $with_budget ? $this->budget($account, $sheet, $seconds, $amount) : NULL,
      'fees' => $fees,
      'persons' => $persons,
      'tickets' => $tickets,
    ];
  }

  /**
   * The budget before, by and after this sheet, or NULL without a budget.
   *
   * Before: the account's other billed sheets, which a draft or a sheet
   * being billed follows; with the monthly reset, those of its start month.
   * The budget of a fixed fee is its fees.
   *
   * @return array{type: string, total: int, before: int, this: int, remaining: int}|null
   *   Seconds for an hours budget, cents for an amount budget.
   */
  private function budget(Account $account, BillingSheet $sheet, int $seconds, ?int $amount): ?array {
    $figures = $this->figures->read($account);
    $type = $figures['unit'];
    if ($type === NULL) {
      return NULL;
    }
    $hours = $type === 'hours';
    $total = (int) $figures['total']['budget'];
    $storage = $this->entityTypeManager->getStorage('bb_track_billing_sheet');
    $query = $storage->getQuery()->accessCheck(FALSE)
      ->condition('account_id', $account->id())
      ->condition('state', 'billed')
      ->condition('id', $sheet->id(), '<>');
    if ($account->get('budget_resets_monthly')->value && $account->get('billing_type')->value !== 'fixed_fee') {
      $query->condition('period_from', substr((string) $sheet->get('period_from')->value, 0, 7), 'STARTS_WITH');
    }
    $before = 0;
    foreach ($storage->loadMultiple($query->execute()) as $other) {
      assert($other instanceof BillingSheet);
      $totals = $this->read($other)['totals'];
      $before += $hours ? $totals['seconds'] : (int) $totals['amount'];
    }
    if ($hours) {
      $before += $this->nonBillableSeconds($account, $sheet);
    }
    $this_sheet = $hours ? $seconds : (int) $amount;
    return [
      'type' => $type,
      'total' => $total,
      'before' => $before,
      'this' => $this_sheet,
      'remaining' => $total - $before - $this_sheet,
    ];
  }

  /**
   * Recorded and approved non-billable seconds that use the hours budget.
   *
   * The whole account, or the sheet's month when the budget resets monthly.
   */
  private function nonBillableSeconds(Account $account, BillingSheet $sheet): int {
    $query = $this->entityTypeManager->getStorage('bb_track_worklog')->getAggregateQuery()->accessCheck(FALSE)
      ->condition('account_id', $account->id())
      ->condition('billing_status', 'non_billable')
      ->condition('state', ['recorded', 'approved'], 'IN')
      ->condition('voided', 0)
      ->aggregate('duration_seconds', 'SUM');
    if ($account->get('budget_resets_monthly')->value) {
      $query->condition('work_date', substr((string) $sheet->get('period_from')->value, 0, 7), 'STARTS_WITH');
    }
    /** @var list<array<string, string|null>> $result */
    $result = $query->execute();
    return (int) ($result[0]['duration_seconds_sum'] ?? 0);
  }

  /**
   * The given fees once each, all of them due and on no other sheet.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account, read inside its lock.
   * @param list<string> $keys
   *   Fee keys.
   *
   * @return list<string>
   *   The keys.
   */
  private function dueFees(Account $account, array $keys): array {
    $fees = $keys === [] ? [] : $this->fees->fees($account);
    foreach ($keys as $key) {
      $fee = $fees[$key] ?? throw new \InvalidArgumentException(sprintf('This billing account has no fee %s.', $key));
      if ($fee['sheet'] !== NULL) {
        throw new \InvalidArgumentException(sprintf('Fee %s is already on billing sheet %s.', $key, $fee['sheet']['number']));
      }
      if (!$fee['due']) {
        throw new \InvalidArgumentException(sprintf(str_starts_with($key, 'month:') ? 'Fee %s has not ended.' : 'Fee %s is not released.', $key));
      }
    }
    return array_values(array_unique($keys));
  }

  /**
   * The fees on the sheet with their present label and amount.
   *
   * @return list<array{key: string, label: string, amount: int}>
   *   The fees.
   */
  private function sheetFees(BillingSheet $sheet, Account $account): array {
    $keys = array_column($sheet->get('fees')->getValue(), 'value');
    $fees = $keys === [] ? [] : $this->fees->fees($account);
    return array_values(array_map(
      static fn (string $key): array => [
        'key' => $key,
        'label' => $fees[$key]['label'],
        'amount' => $fees[$key]['amount'],
      ],
      array_filter($keys, static fn (string $key): bool => isset($fees[$key])),
    ));
  }

  /**
   * Saves the numbered draft under the workspace number lock.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account.
   * @param string $from
   *   First day.
   * @param string $to
   *   Last day.
   * @param string|null $note
   *   The note.
   * @param list<string> $fees
   *   The fee keys.
   */
  private function newSheet(Account $account, string $from, string $to, ?string $note, array $fees): BillingSheet {
    $project = $account->get('project_id')->entity;
    $workspace = $project instanceof BbProjectInterface ? $project->getGroup()?->getWorkspace() : NULL;
    if (!$workspace instanceof BbWorkspaceInterface) {
      throw new \InvalidArgumentException('The account belongs to no workspace.');
    }
    return $this->mutation->run('billing-number:' . $workspace->id(), function () use ($account, $workspace, $from, $to, $note, $fees): BillingSheet {
      $created = $this->time->getRequestTime();
      $year = $this->currentYear();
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
        'fees' => $fees,
        'created' => $created,
        'owner_user_id' => $this->currentUser->id(),
      ]);
      assert($sheet instanceof BillingSheet);
      $sheet->save();
      return $sheet;
    });
  }

  /**
   * Sets billing_sheet_id on the worklogs under their owner locks.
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
    $this->underOwnerLocks($ids, function () use ($ids, $sheet_id, $still_valid): void {
      // A worklog edit holds only its owner lock; recheck now that we do.
      if (!$still_valid($ids)) {
        throw new LockContention();
      }
      $this->mark($ids, $sheet_id, $sheet_id === NULL ? 'open' : 'draft');
    });
  }

  /**
   * Saves sheet and billing status on the worklogs; callers hold the locks.
   *
   * @param list<int> $ids
   *   The worklogs.
   * @param int|null $sheet_id
   *   The sheet, or NULL.
   * @param string $status
   *   The billing status.
   */
  private function mark(array $ids, ?int $sheet_id, string $status): void {
    foreach ($this->entityTypeManager->getStorage('bb_track_worklog')->loadMultiple($ids) as $entry) {
      assert($entry instanceof Worklog);
      $entry->set('billing_sheet_id', $sheet_id)->set('billing_status', $status);
      $entry->billingTransition = TRUE;
      $entry->save();
    }
  }

  /**
   * Runs the work under the owner locks of the worklogs, sorted.
   *
   * Callers hold the account lock; the order is WorklogStorage::delete's.
   *
   * @param list<int> $ids
   *   The worklogs.
   * @param callable(): mixed $work
   *   The work.
   */
  private function underOwnerLocks(array $ids, callable $work): mixed {
    $storage = $this->entityTypeManager->getStorage('bb_track_worklog');
    $owners = [];
    foreach ($storage->loadMultiple($ids) as $entry) {
      if ($entry instanceof Worklog) {
        $owners[(int) $entry->getOwnerId()] = TRUE;
      }
    }
    // Copies loaded before the locks may miss an edit committed meanwhile.
    $work = static function () use ($storage, $ids, $work): mixed {
      $storage->resetCache($ids);
      return $work();
    };
    krsort($owners);
    foreach (array_keys($owners) as $owner) {
      $inner = $work;
      $work = fn() => $this->mutation->run('owner:' . $owner, $inner);
    }
    return $work();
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
