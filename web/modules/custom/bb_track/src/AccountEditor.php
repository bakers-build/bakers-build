<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_core\Entity\BbMilestone;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_track\Entity\Account;

/**
 * Edits a billing account with its terms, milestones and fees together.
 *
 * Values are name, external_id, active and the terms the dialog shows for the
 * posted type. Rows are keyed by milestone UUID, added ones by a new UUID.
 * Messages are keyed like Form API errors: `hourly_rate`,
 * `milestones][<key>][fee`; `milestones][<key>` is a row as a whole and '' the
 * account.
 *
 * @phpstan-type PostedRow array{name: string, fee: string, date: string, removed: bool}
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
final class AccountEditor {

  /**
   * Constructs the application service.
   */
  public function __construct(
    private EntityTypeManagerInterface $entities,
    private WorkTimeMutation $mutation,
    private WorkAssignments $assignments,
    private AccountFees $fees,
    private AccountGuard $guard,
  ) {}

  /**
   * What a released fee or one on a sheet locks, with the reason.
   *
   * A milestone locked on another account keeps its name and date here.
   *
   * @return array<string, string>
   *   Reasons keyed like the messages; a locked row by the row.
   */
  public function locks(Account $account): array {
    $fields = match (AccountValidation::feeKind($account)) {
      'single' => ['fixed_fee', 'fee_planned'],
      'monthly' => ['month_first'],
      default => [],
    };
    $locks = [];
    foreach ($this->fees->fees($account) as $key => $fee) {
      $reason = self::lockReason($account, $fee);
      if ($reason === NULL) {
        continue;
      }
      $locks += array_fill_keys(['billing_type', 'fee_kind'], 'A ' . $reason);
      $row = str_starts_with($key, 'milestone:') ? [self::row(substr($key, 10))] : $fields;
      $locks += array_fill_keys($row, 'This ' . $reason);
    }
    return $locks + $this->sharedLocks($account);
  }

  /**
   * Name and date of the milestones whose fee is locked on another account.
   *
   * @return array<string, string>
   *   Reasons keyed like the messages.
   */
  private function sharedLocks(Account $account): array {
    $locks = [];
    $others = $this->entities->getStorage('bb_track_account')->loadByProperties([
      'project_id' => $account->get('project_id')->target_id,
      'fee_kind' => 'milestones',
    ]);
    foreach ($others as $other) {
      assert($other instanceof Account);
      if ($other->id() === $account->id()) {
        continue;
      }
      foreach ($this->fees->fees($other) as $key => $fee) {
        $reason = self::lockReason($other, $fee);
        if ($reason !== NULL) {
          $row = self::row(substr($key, 10));
          $locks += array_fill_keys([$row . '][name', $row . '][date'], sprintf('On billing account %s, the %s', $other->label(), $reason));
        }
      }
    }
    return $locks;
  }

  /**
   * Why a fee is locked, without its article, or NULL.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account of the fee.
   * @param array<string, mixed> $fee
   *   A fee as AccountFees::fees() returns it.
   */
  private static function lockReason(Account $account, array $fee): ?string {
    return match (TRUE) {
      $fee['sheet'] !== NULL => sprintf('fee is on billing sheet %s. Void the sheet to change it.', $fee['sheet']['number']),
      // An archived account takes no release back, but its sheet can be voided.
      $fee['released'] !== NULL && !$account->get('active')->value => 'fee is released. The account is archived, so this cannot be changed.',
      $fee['released'] !== NULL => 'fee is released. Take the release back to change it.',
      default => NULL,
    };
  }

  /**
   * The messages apply() would refuse the values with.
   *
   * @param \Drupal\bb_core\Entity\BbProjectInterface $project
   *   The project.
   * @param int|null $id
   *   The account, or NULL for a new one.
   * @param array<string, mixed> $values
   *   Name, external ID, active and the shown terms.
   * @param array<string, PostedRow> $rows
   *   Every milestone row the dialog showed or added.
   *
   * @return array<string, string>
   *   Messages.
   */
  public function check(BbProjectInterface $project, ?int $id, array $values, array $rows): array {
    return $this->plan($project, $id, $values, $rows)['errors'];
  }

  /**
   * Stores account, milestones and fees, or nothing.
   *
   * @param \Drupal\bb_core\Entity\BbProjectInterface $project
   *   The project.
   * @param int|null $id
   *   The account, or NULL for a new one.
   * @param array<string, mixed> $values
   *   Name, external ID, active and the shown terms.
   * @param array<string, PostedRow> $rows
   *   Every milestone row the dialog showed or added.
   *
   * @return array<string, string>
   *   Messages; when non-empty nothing was written.
   */
  public function apply(BbProjectInterface $project, ?int $id, array $values, array $rows): array {
    $write = function () use ($project, $id, $values, $rows): array {
      $plan = $this->plan($project, $id, $values, $rows);
      if ($plan['errors'] !== []) {
        return $plan['errors'];
      }
      $plain = array_intersect_key($values, array_flip(['name', 'external_id']));
      $account = $this->assignments->saveAccount((int) $project->id(), $plain, $id);
      foreach ($plan['milestones'] as $milestone) {
        $milestone->save();
      }
      $this->fees->saveFees($account, $plan['terms'], $plan['fees']);
      // Last: an archived account takes no fees.
      if (!$values['active']) {
        $this->assignments->saveAccount((int) $project->id(), $plain + ['active' => FALSE], (int) $account->id());
      }
      return [];
    };
    try {
      // The lock order of AccountFees: a sheet takes only the account's lock.
      return $this->mutation->run('assignments', fn (): array => $id === NULL ? $write() : $this->mutation->run('account:' . $id, $write));
    }
    catch (\InvalidArgumentException | \DomainException $error) {
      return ['' => $error->getMessage()];
    }
  }

  /**
   * Checks everything against what is stored now.
   *
   * @param \Drupal\bb_core\Entity\BbProjectInterface $project
   *   The project.
   * @param int|null $id
   *   The account, or NULL for a new one.
   * @param array<string, mixed> $values
   *   Name, external ID, active and the shown terms.
   * @param array<string, PostedRow> $rows
   *   Milestone rows.
   *
   * @return array{errors: array<string, string>, terms: array<string, mixed>, milestones: list<\Drupal\bb_core\Entity\BbMilestone>, fees: list<array{milestone: \Drupal\bb_core\Entity\BbMilestone, fee: string}>|null}
   *   Messages, or what to write: terms, changed milestones and the fee list.
   */
  private function plan(BbProjectInterface $project, ?int $id, array $values, array $rows): array {
    $plan = ['errors' => [], 'terms' => [], 'milestones' => [], 'fees' => NULL];
    // The form loaded them before the locks were taken.
    $cached = [
      'bb_track_account' => 'project_id',
      'bb_track_milestone_fee' => 'account_id.entity.project_id',
      'bb_milestone' => 'project_id',
    ];
    foreach ($cached as $type => $field) {
      $storage = $this->entities->getStorage($type);
      $ids = $storage->getQuery()->accessCheck(FALSE)->condition($field, $project->id())->execute();
      // Without ids it clears the entity cache of the whole site.
      if ($ids !== []) {
        $storage->resetCache($ids);
      }
    }
    $storage = $this->entities->getStorage('bb_track_account');
    $account = $id === NULL ? $storage->create(['project_id' => $project->id()]) : $storage->loadUnchanged($id);
    if (!$account instanceof Account || !$account->get('active')->value) {
      $plan['errors'][''] = 'This billing account was archived. Reload the page.';
      return $plan;
    }
    $locks = $this->locks($account);
    $stored = AccountValidation::termsOf($account);
    $plan['terms'] = self::shownTerms(array_intersect_key($values, array_flip(AccountValidation::TERMS)), $stored);
    $terms = AccountValidation::merge($stored, $plan['terms']);
    $changed = array_flip(AccountValidation::changed($terms, $stored));
    $type_locked = array_intersect_key($locks, $changed, array_flip(['billing_type', 'fee_kind']));
    if ($type_locked !== []) {
      // The other fields belong to a type the account cannot take.
      $plan['errors'] = array_slice($type_locked, 0, 1);
      return $plan;
    }
    $plan['errors'] = array_intersect_key($locks, $changed)
      + self::plainErrors($account, $values)
      + $this->termErrors($account, $terms);
    if ($terms['billing_type'] === 'fixed_fee' && $terms['fee_kind'] === 'milestones') {
      return $this->planRows($plan, $project, $account, $locks, $rows);
    }
    return $plan;
  }

  /**
   * The shown terms, with those a new type or no budget leaves behind cleared.
   *
   * A fixed fee shows no budget and keeps a stored one.
   *
   * @param array<string, mixed> $terms
   *   The shown terms.
   * @param array<string, mixed> $stored
   *   The stored terms.
   *
   * @return array<string, mixed>
   *   The terms to write.
   */
  private static function shownTerms(array $terms, array $stored): array {
    if (isset($terms['budget_kind']) || $terms['billing_type'] !== $stored['billing_type']) {
      $terms += ['budget_kind' => 'none', 'budget_value' => NULL, 'budget_resets_monthly' => FALSE];
    }
    return $terms;
  }

  /**
   * Messages for name, external ID and archiving.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The stored account.
   * @param array<string, mixed> $values
   *   The values.
   *
   * @return array<string, string>
   *   Messages.
   */
  private static function plainErrors(Account $account, array $values): array {
    $errors = [];
    $checks = [
      'name' => ['name' => $values['name']],
      'external_id' => ['name' => '-', 'external_id' => $values['external_id']],
    ];
    foreach ($checks as $field => $checked) {
      try {
        AccountValidation::values($checked);
      }
      catch (\InvalidArgumentException $error) {
        $errors[$field] = $error->getMessage();
      }
    }
    if (!$values['active'] && $account->get('is_default')->value) {
      $errors['active'] = 'Make another billing account the default before archiving this one.';
    }
    return $errors;
  }

  /**
   * Messages for the terms, sheets included.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The stored account.
   * @param array<string, mixed> $terms
   *   All terms as they would be stored.
   *
   * @return array<string, string>
   *   Messages.
   */
  private function termErrors(Account $account, array $terms): array {
    $errors = AccountValidation::terms($terms);
    try {
      if (!$account->isNew()) {
        $this->guard->checkDrafts((clone $account)->set('billing_type', $terms['billing_type']), $account);
      }
    }
    catch (\DomainException $error) {
      $errors += ['billing_type' => $error->getMessage()];
    }
    if ($terms['fee_kind'] === 'monthly' && $terms['month_last'] !== NULL) {
      $sheets = array_filter(array_column($this->fees->fees($account), 'sheet', 'label'));
      $last = $sheets === [] ? '' : (string) max(array_keys($sheets));
      if ($terms['month_last'] < $last) {
        $errors += ['month_last' => sprintf('Month %s is on billing sheet %s. The last month cannot be earlier.', $last, $sheets[$last]['number'])];
      }
    }
    return $errors;
  }

  /**
   * Adds the milestones and fees of the rows to the plan.
   *
   * @param array{errors: array<string, string>, terms: array<string, mixed>, milestones: list<\Drupal\bb_core\Entity\BbMilestone>, fees: list<array{milestone: \Drupal\bb_core\Entity\BbMilestone, fee: string}>|null} $plan
   *   The plan so far.
   * @param \Drupal\bb_core\Entity\BbProjectInterface $project
   *   The project.
   * @param \Drupal\bb_track\Entity\Account $account
   *   The stored account.
   * @param array<string, string> $locks
   *   Its locks.
   * @param array<string, PostedRow> $rows
   *   Milestone rows.
   *
   * @return array{errors: array<string, string>, terms: array<string, mixed>, milestones: list<\Drupal\bb_core\Entity\BbMilestone>, fees: list<array{milestone: \Drupal\bb_core\Entity\BbMilestone, fee: string}>|null}
   *   The plan.
   */
  private function planRows(array $plan, BbProjectInterface $project, Account $account, array $locks, array $rows): array {
    $stored = [];
    foreach ($this->fees->milestoneFees($account) as $key => $fee) {
      $milestone = $fee->get('milestone_id')->entity;
      assert($milestone instanceof BbMilestone);
      $stored[substr($key, 10)] = ['milestone' => $milestone, 'fee' => (string) $fee->get('fee')->value];
    }
    $plan['errors'] += $this->removedErrors(array_diff_key($rows, $stored));
    $unseen = array_diff_key($stored, $rows);
    $listed = [];
    $plan['fees'] = [];
    foreach ($rows as $key => $row) {
      if ($row['removed']) {
        $plan['errors'] += array_intersect_key($locks, [self::row($key) => TRUE]);
        continue;
      }
      $planned = $this->planRow($project, $row, $stored[$key]['milestone'] ?? NULL, $stored, $locks);
      $milestone = $planned['milestone'];
      $uuid = (string) $milestone->uuid();
      unset($unseen[$uuid]);
      $entry = [
        'name' => mb_strtolower(trim($planned['name'])),
        'uuid' => $uuid,
        'kept' => $row['name'] === ($stored[$key]['milestone'] ?? NULL)?->getName(),
      ];
      if (self::isListed($entry, $listed)) {
        $planned['errors']['name'] = sprintf('Milestone %s is listed twice.', $planned['name']);
      }
      $listed[] = $entry;
      foreach ($planned['errors'] as $field => $message) {
        $plan['errors'][self::row($key) . '][' . $field] = $message;
      }
      if ($planned['changed']) {
        $plan['milestones'][] = $milestone;
      }
      $plan['fees'][] = ['milestone' => $milestone, 'fee' => $row['fee']];
    }
    if ($unseen !== []) {
      $plan['errors'][''] = 'Another milestone was added to this billing account. Reload the page.';
    }
    return $plan;
  }

  /**
   * Whether an earlier row has the same milestone or name.
   *
   * Two stored names that stay may differ only by outer spaces.
   *
   * @param array{name: string, uuid: string, kept: bool} $entry
   *   The normalized name, the milestone and whether its stored name stays.
   * @param list<array{name: string, uuid: string, kept: bool}> $listed
   *   The earlier rows.
   */
  private static function isListed(array $entry, array $listed): bool {
    foreach ($entry['name'] === '' ? [] : $listed as $other) {
      if ($other['uuid'] === $entry['uuid'] || ($other['name'] === $entry['name'] && !($other['kept'] && $entry['kept']))) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The message for rows whose fee was removed since the dialog opened.
   *
   * @param array<string, PostedRow> $rows
   *   The rows without a stored fee.
   *
   * @return array<string, string>
   *   Messages.
   */
  private function removedErrors(array $rows): array {
    $kept = array_filter($rows, static fn (array $row): bool => !$row['removed']);
    // An added row has a new UUID, never one of a stored milestone.
    $known = $kept === [] ? [] : $this->entities->getStorage('bb_milestone')->loadByProperties(['uuid' => array_keys($kept)]);
    return $known === [] ? [] : ['' => 'A milestone was removed from this billing account. Reload the page.'];
  }

  /**
   * Checks one row that stays and puts its name and date on the milestone.
   *
   * @param \Drupal\bb_core\Entity\BbProjectInterface $project
   *   The project.
   * @param PostedRow $row
   *   The row.
   * @param \Drupal\bb_core\Entity\BbMilestone|null $own
   *   The milestone of a stored row; NULL for an added one.
   * @param array<string, array{milestone: \Drupal\bb_core\Entity\BbMilestone, fee: string}> $stored
   *   The account's milestones and fees by UUID.
   * @param array<string, string> $locks
   *   The account's locks.
   *
   * @return array{milestone: \Drupal\bb_core\Entity\BbMilestone, name: string, changed: bool, errors: array<string, string>}
   *   The milestone, its name, whether to save it, and messages by field.
   */
  private function planRow(BbProjectInterface $project, array $row, ?BbMilestone $own, array $stored, array $locks): array {
    // An unchanged name stays as stored, outer spaces included.
    $row['name'] = $row['name'] === $own?->getName() ? $row['name'] : trim($row['name']);
    $milestone = clone ($own ?? $this->milestone($project, $row['name']));
    $before = ['name' => (string) $milestone->getName(), 'date' => (string) $milestone->getDate()];
    if ($own === NULL && !$milestone->isNew()) {
      // Reused: it keeps its spelling, and its date unless one was typed.
      $row = ['name' => $before['name'], 'date' => $row['date'] ?: $before['date']] + $row;
    }
    $uuid = (string) $milestone->uuid();
    $errors = self::lockErrors($locks, self::row($uuid), $row, $before + ['fee' => $stored[$uuid]['fee'] ?? '']);
    if (!isset($locks[self::row($uuid)])) {
      $errors += self::rowErrors($milestone->set('name', $row['name'])->set('date', $row['date'] ?: NULL), $row);
    }
    return [
      'milestone' => $milestone,
      'name' => $row['name'],
      'changed' => $milestone->isNew() || $before !== ['name' => $row['name'], 'date' => $row['date']],
      'errors' => $errors,
    ];
  }

  /**
   * The project's milestone of this name, or a new one.
   */
  private function milestone(BbProjectInterface $project, string $name): BbMilestone {
    $storage = $this->entities->getStorage('bb_milestone');
    $found = $name === '' ? [] : $storage->loadByProperties(['project_id' => $project->id(), 'name' => $name]);
    $milestone = reset($found) ?: $storage->create(['project_id' => $project->id(), 'name' => $name]);
    assert($milestone instanceof BbMilestone);
    return $milestone;
  }

  /**
   * Messages for a row that can change.
   *
   * @param \Drupal\bb_core\Entity\BbMilestone $milestone
   *   The milestone with the posted name and date.
   * @param PostedRow $row
   *   The row.
   *
   * @return array<string, string>
   *   Messages by field.
   */
  private static function rowErrors(BbMilestone $milestone, array $row): array {
    $errors = array_filter([
      'name' => $row['name'] === '' ? 'Enter a milestone.' : NULL,
      'fee' => AccountValidation::feeError($row['fee'] === '' ? NULL : $row['fee']),
    ]);
    foreach ($milestone->validate() as $violation) {
      $field = explode('.', $violation->getPropertyPath())[0];
      $errors += [$field => PlainTextOutput::renderFromHtml($violation->getMessage())];
    }
    return $errors;
  }

  /**
   * The lock's reason at every locked field that differs from the stored one.
   *
   * @param array<string, string> $locks
   *   The account's locks.
   * @param string $key
   *   The message key of the milestone's row.
   * @param PostedRow $row
   *   The row.
   * @param array{name: string, date: string, fee: string} $stored
   *   What is stored.
   *
   * @return array<string, string>
   *   Messages by field.
   */
  private static function lockErrors(array $locks, string $key, array $row, array $stored): array {
    $errors = [];
    foreach (array_intersect_key($row, $stored) as $field => $posted) {
      // Only the fee compares as a number: a milestone may be named 1.0.
      $changed = $field === 'fee' ? AccountValidation::changed(['fee' => $posted], $stored) !== [] : $posted !== $stored[$field];
      $reason = $locks[$key] ?? $locks[$key . '][' . $field] ?? NULL;
      if ($changed && $reason !== NULL) {
        $errors[$field] = $reason;
      }
    }
    return $errors;
  }

  /**
   * The message key of a milestone row.
   */
  private static function row(string $key): string {
    return 'milestones][' . $key;
  }

}
