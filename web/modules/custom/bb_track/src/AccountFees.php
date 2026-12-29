<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Entity\BbMilestone;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Entity\MilestoneFee;

/**
 * The fees of fixed-fee accounts: the only writer of fees and releases.
 *
 * A fee has a key: single, milestone:<milestone uuid> or month:YYYY-MM. A
 * single fee and a milestone fee are due once released, a month once it has
 * ended. A fee is taken while a draft or billed sheet holds its key.
 *
 * One class by design: every rule that locks a fee, in one place.
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
final class AccountFees {

  /**
   * Constructs the fee service.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entities,
    private readonly WorkTimeMutation $mutation,
    private readonly AccountInterface $currentUser,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Changes the account's terms and, when given, its list of milestone fees.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account.
   * @param array<string, mixed> $terms
   *   Any AccountValidation::TERMS; others keep their value, or are cleared
   *   when the new type or fee kind cannot carry them.
   * @param list<array{milestone: \Drupal\bb_core\Entity\BbMilestone, fee: string}>|null $milestoneFees
   *   The complete ordered list, or NULL to leave it.
   *
   * @throws \DomainException|\InvalidArgumentException
   *   When refused; nothing is saved then.
   */
  public function saveFees(Account $account, array $terms, ?array $milestoneFees): Account {
    return $this->locked($account, function (Account $account) use ($terms, $milestoneFees): Account {
      $stored = AccountValidation::termsOf($account);
      $merged = AccountValidation::merge($stored, $terms);
      $errors = AccountValidation::terms($merged);
      if ($errors !== []) {
        throw new \InvalidArgumentException(reset($errors));
      }
      $milestones = $merged['billing_type'] === 'fixed_fee' && $merged['fee_kind'] === 'milestones';
      if (!$milestones && ($milestoneFees ?? []) !== []) {
        throw new \InvalidArgumentException('Only a Milestones account carries milestone fees.');
      }
      // Fees go before the account leaves the kind; its guard asks for that.
      $list = $milestones ? $milestoneFees : [];
      if ($list !== NULL) {
        $this->replaceMilestoneFees($account, $list);
      }
      foreach (AccountValidation::changed($merged, $stored) as $name) {
        $account->set($name, $merged[$name]);
      }
      $account->save();
      return $account;
    });
  }

  /**
   * Releases a single or milestone fee for billing, by the current user.
   *
   * @throws \DomainException
   *   When refused; nothing is saved then.
   */
  public function release(Account $account, string $key): void {
    $this->locked($account, function (Account $account) use ($key): void {
      $fee = $this->releasable($account, $key);
      if ($fee['released'] !== NULL) {
        throw new \DomainException('This fee is already released.');
      }
      $this->setRelease($account, $key, $this->time->getRequestTime(), (int) $this->currentUser->id());
    });
  }

  /**
   * Takes a release back while the fee is on no draft or billed sheet.
   *
   * @throws \DomainException
   *   When refused; nothing is saved then.
   */
  public function takeBack(Account $account, string $key): void {
    $this->locked($account, function (Account $account) use ($key): void {
      $fee = $this->releasable($account, $key);
      if ($fee['released'] === NULL) {
        throw new \DomainException('This fee is not released.');
      }
      $this->setRelease($account, $key, NULL, NULL);
    });
  }

  /**
   * The fee keys on a draft or billed sheet of the account.
   *
   * Writers call it inside the account lock.
   *
   * @return array<string, int>
   *   The sheet id per fee key.
   */
  public function takenKeys(Account $account): array {
    return array_map(static fn (BillingSheet $sheet): int => (int) $sheet->id(), $this->sheets($account));
  }

  /**
   * Every fee of the account in order: single, milestones or months so far.
   *
   * @return array<string, array{label: string, amount: int, planned: ?string, released: ?int, released_by: ?array{uid: int, name: string}, due: bool, sheet: ?array{uuid: string, number: string, state: string}}>
   *   Amounts in cents by fee key. A billed fee keeps its billed amount.
   */
  public function fees(Account $account): array {
    $fees = match (AccountValidation::feeKind($account)) {
      'single' => ['single' => self::fee(
        'Fixed fee',
        $account->get('fixed_fee')->value,
        $account->get('fee_planned')->value,
        $account->get('fee_released')->value,
        $account->get('fee_released_by')->entity,
      )],
      'milestones' => array_map(static function (MilestoneFee $fee): array {
        $milestone = $fee->get('milestone_id')->entity;
        assert($milestone instanceof BbMilestone);
        return self::fee($milestone->getName(), $fee->get('fee')->value, $milestone->getDate(), $fee->get('released')->value, $fee->get('released_by')->entity);
      }, $this->milestoneFees($account)),
      'monthly' => $this->months($account),
      default => [],
    };
    $sheets = $fees === [] ? [] : $this->sheets($account);
    foreach ($fees as $key => $fee) {
      if (!isset($sheets[$key])) {
        continue;
      }
      $state = (string) $sheets[$key]->get('state')->value;
      $fee['sheet'] = [
        'uuid' => (string) $sheets[$key]->uuid(),
        'number' => (string) $sheets[$key]->get('number')->value,
        'state' => $state,
      ];
      if ($state === 'billed') {
        $snapshot = json_decode((string) $sheets[$key]->get('snapshot')->value, TRUE);
        $fee['amount'] = array_column($snapshot['fees'] ?? [], 'amount', 'key')[$key] ?? $fee['amount'];
      }
      $fees[$key] = $fee;
    }
    return $fees;
  }

  /**
   * The current month in the site time zone, YYYY-MM.
   */
  public function currentMonth(): string {
    return substr($this->today(), 0, 7);
  }

  /**
   * The current day in the site time zone, YYYY-MM-DD.
   */
  public function today(): string {
    $timezone = new \DateTimeZone($this->configFactory->get('system.date')->get('timezone.default') ?: 'UTC');
    return (new \DateTimeImmutable('@' . $this->time->getRequestTime()))->setTimezone($timezone)->format('Y-m-d');
  }

  /**
   * The account's milestone fees in their order, keyed by fee key.
   *
   * @return array<string, \Drupal\bb_track\Entity\MilestoneFee>
   *   The fees.
   */
  public function milestoneFees(Account $account): array {
    if ($account->isNew()) {
      return [];
    }
    $storage = $this->entities->getStorage('bb_track_milestone_fee');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('account_id', $account->id())->sort('weight')->sort('id')->execute();
    $fees = [];
    foreach ($storage->loadMultiple($ids) as $fee) {
      assert($fee instanceof MilestoneFee);
      $fees['milestone:' . $fee->get('milestone_id')->entity?->uuid()] = $fee;
    }
    return $fees;
  }

  /**
   * Runs a write on the fresh account, for its editors, under both locks.
   *
   * The lock order of every account write: assignments, then the account.
   */
  private function locked(Account $account, callable $write): mixed {
    $id = $account->id();
    return $this->mutation->run('assignments', fn (): mixed => $this->mutation->run('account:' . $id, function () use ($id, $write): mixed {
      $account = $this->entities->getStorage('bb_track_account')->loadUnchanged($id);
      if (!$account instanceof Account || !$account->get('project_id')->entity?->access('update', $this->currentUser)) {
        throw new \DomainException('You cannot configure billing accounts for this project.');
      }
      if (!$account->get('active')->value) {
        throw new \DomainException('Archived billing accounts cannot be edited.');
      }
      $storage = $this->entities->getStorage('bb_track_milestone_fee');
      $fees = $storage->getQuery()->accessCheck(FALSE)->condition('account_id', $id)->execute();
      // Without ids it clears the entity cache of the whole site.
      if ($fees !== []) {
        $storage->resetCache($fees);
      }
      $account->checkedFees = TRUE;
      return $write($account);
    }));
  }

  /**
   * The fee, if it can be released or taken back at all.
   *
   * @return array{label: string, amount: int, planned: ?string, released: ?int, released_by: ?array{uid: int, name: string}, due: bool, sheet: ?array{uuid: string, number: string, state: string}}
   *   The fee as fees() returns it.
   */
  private function releasable(Account $account, string $key): array {
    if (AccountValidation::feeKind($account) === 'monthly' && str_starts_with($key, 'month:')) {
      throw new \DomainException('A month is due once it has ended and is not released.');
    }
    $fee = $this->fees($account)[$key] ?? throw new \DomainException(sprintf('This billing account has no fee %s.', $key));
    if ($fee['sheet'] !== NULL) {
      throw new \DomainException(sprintf('This fee is on billing sheet %s. Void the sheet first.', $fee['sheet']['number']));
    }
    return $fee;
  }

  /**
   * Stores or clears who released a fee and when.
   */
  private function setRelease(Account $account, string $key, ?int $time, ?int $user): void {
    if ($key === 'single') {
      $account->set('fee_released', $time)->set('fee_released_by', $user)->save();
      return;
    }
    $fee = $this->milestoneFees($account)[$key];
    $fee->checkedWrite = TRUE;
    $fee->set('released', $time)->set('released_by', $user)->save();
  }

  /**
   * Makes the given list the account's milestone fees.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account.
   * @param list<array{milestone: \Drupal\bb_core\Entity\BbMilestone, fee: string}> $list
   *   The complete ordered list.
   */
  private function replaceMilestoneFees(Account $account, array $list): void {
    $stored = $this->milestoneFees($account);
    $taken = $this->takenKeys($account);
    $kept = [];
    foreach ($list as $weight => ['milestone' => $milestone, 'fee' => $amount]) {
      $key = 'milestone:' . $milestone->uuid();
      if (isset($kept[$key])) {
        throw new \InvalidArgumentException(sprintf('Milestone %s is listed twice.', $milestone->getName()));
      }
      if ((int) $milestone->get('project_id')->target_id !== (int) $account->get('project_id')->target_id) {
        throw new \InvalidArgumentException(sprintf('Milestone %s belongs to another project.', $milestone->getName()));
      }
      $error = AccountValidation::feeError($amount);
      if ($error !== NULL) {
        throw new \InvalidArgumentException($error);
      }
      $kept[$key] = $fee = $stored[$key] ?? $this->entities->getStorage('bb_track_milestone_fee')
        ->create(['account_id' => $account->id(), 'milestone_id' => $milestone->id()]);
      assert($fee instanceof MilestoneFee);
      if (!$fee->isNew() && (float) $fee->get('fee')->value !== (float) $amount) {
        self::requireOpen($fee, isset($taken[$key]));
      }
      $fee->checkedWrite = TRUE;
      $fee->set('fee', $amount)->set('weight', $weight)->save();
    }
    foreach (array_diff_key($stored, $kept) as $key => $fee) {
      self::requireOpen($fee, isset($taken[$key]));
      $fee->checkedWrite = TRUE;
      $fee->delete();
    }
  }

  /**
   * Refuses to change or remove a milestone fee that is released or taken.
   */
  private static function requireOpen(MilestoneFee $fee, bool $taken): void {
    if ($taken) {
      throw new \DomainException('A fee on a billing sheet cannot be changed or removed. Void the sheet first.');
    }
    if (!$fee->get('released')->isEmpty()) {
      throw new \DomainException('The fee is released. Take the release back before changing it.');
    }
  }

  /**
   * The monthly fee per month from the first up to now or the last month.
   *
   * @return array<string, array{label: string, amount: int, planned: ?string, released: ?int, released_by: ?array{uid: int, name: string}, due: bool, sheet: ?array{uuid: string, number: string, state: string}}>
   *   Fees by key.
   */
  private function months(Account $account): array {
    $current = $this->currentMonth();
    $last = min($current, $account->get('month_last')->value ?? $current);
    $fees = [];
    $month = new \DateTimeImmutable($account->get('month_first')->value . '-01');
    while ($month->format('Y-m') <= $last) {
      $name = $month->format('Y-m');
      $fee = self::fee($name, $account->get('fixed_fee')->value);
      $fee['due'] = $name < $current;
      $fees['month:' . $name] = $fee;
      $month = $month->modify('+1 month');
    }
    return $fees;
  }

  /**
   * One fee on no sheet yet.
   *
   * @return array{label: string, amount: int, planned: ?string, released: ?int, released_by: ?array{uid: int, name: string}, due: bool, sheet: ?array{uuid: string, number: string, state: string}}
   *   The fee.
   */
  private static function fee(string $label, ?string $amount, ?string $planned = NULL, mixed $released = NULL, mixed $user = NULL): array {
    return [
      'label' => $label,
      'amount' => (int) AccountFigures::cents($amount),
      'planned' => $planned,
      'released' => $released === NULL ? NULL : (int) $released,
      'released_by' => $user instanceof AccountInterface ? [
        'uid' => (int) $user->id(),
        'name' => (string) $user->getDisplayName(),
      ] : NULL,
      'due' => $released !== NULL,
      'sheet' => NULL,
    ];
  }

  /**
   * The draft or billed sheet holding each fee key, fresh from storage.
   *
   * @return array<string, \Drupal\bb_track\Entity\BillingSheet>
   *   Sheets by fee key.
   */
  private function sheets(Account $account): array {
    $storage = $this->entities->getStorage('bb_track_billing_sheet');
    $ids = $account->isNew() ? [] : $storage->getQuery()->accessCheck(FALSE)
      ->condition('account_id', $account->id())
      ->condition('state', 'voided', '<>')
      ->exists('fees')
      ->sort('id')->execute();
    // Without ids it clears the entity cache of the whole site.
    if ($ids === []) {
      return [];
    }
    $storage->resetCache($ids);
    $sheets = [];
    foreach ($storage->loadMultiple($ids) as $sheet) {
      assert($sheet instanceof BillingSheet);
      foreach (array_column($sheet->get('fees')->getValue(), 'value') as $key) {
        $sheets[$key] = $sheet;
      }
    }
    return $sheets;
  }

}
