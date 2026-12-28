<?php

declare(strict_types=1);

namespace Drupal\bb_track\Statistics;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_track\AccountFees;
use Drupal\bb_track\AccountFigures;
use Drupal\bb_track\AccountValidation;
use Drupal\bb_track\BillingSheets;
use Drupal\bb_track\Entity\Account;

/**
 * The billing accounts of a workspace with their budget and open billing.
 *
 * Rows, counts, total and filter options come from one list: the accounts
 * the current user may view and whose prices they may read.
 */
final class Budgets {

  /**
   * The budget statuses a filter selects.
   */
  public const array STATUSES = ['over', 'within', 'none'];

  /**
   * Constructs the service.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entities,
    private readonly AccountFigures $figures,
    private readonly AccountFees $fees,
    private readonly BillingSheets $sheets,
  ) {}

  /**
   * The accounts matching state and filters, by group and name.
   *
   * @param \Drupal\bb_core\Entity\BbWorkspaceInterface $workspace
   *   The workspace.
   * @param string $state
   *   Either `active` or `archived`.
   * @param array<mixed> $requested
   *   Values per filter `group`, `project`, `type` and `status`, as they came
   *   with the request; what no visible account has is dropped.
   *
   * @return array{rows: list<array<string, mixed>>, all: int, ready: int, unknown: int, filters: array<string, list<string>>, options: array<string, list<array{value: string, label: string}>>}
   *   all counts every visible account of any state. ready sums the rows in
   *   cents, without the unknown ones, which unknown counts.
   */
  public function read(BbWorkspaceInterface $workspace, string $state, array $requested): array {
    $visible = $this->visible($workspace);
    $options = self::options($visible);
    $filters = self::accepted($requested, $options);
    $rows = [];
    foreach ($visible as $facts) {
      if ((bool) $facts['account']->get('active')->value === ($state === 'archived') || !self::matches($facts, $filters)) {
        continue;
      }
      $row = $facts + $this->budget($facts['account']);
      if (!isset($filters['status']) || in_array($row['status'], $filters['status'], TRUE)) {
        $rows[] = $row + $this->billing($facts['account'], $row['figures']);
      }
    }
    $ready = array_column($rows, 'ready');
    return [
      'rows' => $rows,
      'all' => count($visible),
      'ready' => (int) array_sum($ready),
      'unknown' => count(array_keys($ready, NULL, TRUE)),
      'filters' => $filters,
      'options' => $options,
    ];
  }

  /**
   * Whether the current user may see this account of the workspace priced.
   */
  public function includes(BbWorkspaceInterface $workspace, Account $account): bool {
    $group = self::parent(self::parent($account, 'project_id'), 'group_id');
    return $group !== NULL && (int) $group->get('workspace_id')->target_id === (int) $workspace->id()
      && $account->access('view') && $account->get('hourly_rate')->access('view');
  }

  /**
   * The entity this one refers to in a field, if any.
   */
  private static function parent(?ContentEntityInterface $entity, string $field): ?ContentEntityInterface {
    $parent = $entity?->get($field)->entity;
    return $parent instanceof ContentEntityInterface ? $parent : NULL;
  }

  /**
   * Every account of the workspace the current user may see with its prices.
   *
   * @return list<array{account: \Drupal\bb_track\Entity\Account, project: \Drupal\Core\Entity\ContentEntityInterface, group: \Drupal\Core\Entity\ContentEntityInterface}>
   *   Accounts with their project and group, by group and name.
   */
  private function visible(BbWorkspaceInterface $workspace): array {
    $storage = $this->entities->getStorage('bb_track_account');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('project_id.entity.group_id.entity.workspace_id', $workspace->id())->execute();
    $visible = [];
    foreach ($storage->loadMultiple($ids) as $account) {
      // Access is decided here, per account, as everywhere else it is shown.
      if ($account instanceof Account && $this->includes($workspace, $account)) {
        $project = self::parent($account, 'project_id');
        $group = self::parent($project, 'group_id');
        assert($project !== NULL && $group !== NULL);
        $visible[] = ['account' => $account, 'project' => $project, 'group' => $group];
      }
    }
    usort($visible, static fn (array $left, array $right): int => strnatcasecmp((string) $left['group']->label(), (string) $right['group']->label())
      ?: (int) $left['group']->id() <=> (int) $right['group']->id()
      ?: strnatcasecmp((string) $left['account']->label(), (string) $right['account']->label()));
    return $visible;
  }

  /**
   * The values each filter offers; budget statuses are always the same.
   *
   * @param list<array{account: \Drupal\bb_track\Entity\Account, project: \Drupal\Core\Entity\ContentEntityInterface, group: \Drupal\Core\Entity\ContentEntityInterface}> $visible
   *   What visible() returned.
   *
   * @return array<string, list<array{value: string, label: string}>>
   *   Options by filter.
   */
  private static function options(array $visible): array {
    $options = ['group' => [], 'project' => [], 'type' => []];
    foreach ($visible as $facts) {
      foreach (['group', 'project'] as $key) {
        $options[$key][(string) $facts[$key]->uuid()] = (string) $facts[$key]->label();
      }
      $type = self::type($facts['account']);
      $options['type'][$type] = BudgetsTable::TYPES[$type];
    }
    return array_map(static function (array $labels): array {
      natcasesort($labels);
      return array_map(static fn (string $value, string $label): array => ['value' => $value, 'label' => $label], array_keys($labels), $labels);
    }, $options);
  }

  /**
   * The requested values that are on offer.
   *
   * @param array<mixed> $requested
   *   Values per filter.
   * @param array<string, list<array{value: string, label: string}>> $options
   *   What options() returned.
   *
   * @return array<string, list<string>>
   *   Accepted values of the filters that have any.
   */
  private static function accepted(array $requested, array $options): array {
    $offered = array_map(static fn (array $list): array => array_column($list, 'value'), $options) + ['status' => self::STATUSES];
    $accepted = [];
    foreach ($offered as $key => $values) {
      $given = is_array($requested[$key] ?? NULL) ? $requested[$key] : [];
      $accepted[$key] = array_values(array_filter($values, static fn (string $value): bool => in_array($value, $given, TRUE)));
    }
    return array_filter($accepted);
  }

  /**
   * Whether the account is in the selected groups, projects and types.
   *
   * @param array{account: \Drupal\bb_track\Entity\Account, project: \Drupal\Core\Entity\ContentEntityInterface, group: \Drupal\Core\Entity\ContentEntityInterface} $facts
   *   One entry of visible().
   * @param array<string, list<string>> $filters
   *   The accepted filters.
   */
  private static function matches(array $facts, array $filters): bool {
    $own = [
      'group' => $facts['group']->uuid(),
      'project' => $facts['project']->uuid(),
      'type' => self::type($facts['account']),
    ];
    foreach (array_intersect_key($filters, $own) as $key => $values) {
      if (!in_array($own[$key], $values, TRUE)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * The figures, those of the row, and what they say about the budget.
   *
   * @return array{figures: array<string, mixed>, shown: array<string, mixed>, month: ?string, status: ?string}
   *   shown holds budget, recorded and remaining: of the month named by
   *   month, else in total. status is NULL while remaining is unknown.
   */
  private function budget(Account $account): array {
    $figures = $this->figures->read($account);
    $shown = $figures['total'];
    $kind = AccountValidation::feeKind($account);
    // Fees replace the hourly budget, so its monthly reset does not count.
    $month = $kind === NULL && $account->get('budget_resets_monthly')->value ? $this->fees->currentMonth() : NULL;
    if ($kind === 'monthly' && $figures['parts'] !== []) {
      // Months run up to now or to the last one, so the last one counts.
      $shown = $figures['parts'][array_key_last($figures['parts'])];
      $month = $shown['label'];
    }
    elseif ($kind !== NULL && $figures['parts'] === []) {
      // No fee yet is no budget, not a budget of nothing.
      $shown['budget'] = $shown['remaining'] = NULL;
    }
    $status = match (TRUE) {
      $shown['budget'] === NULL => 'none',
      $shown['remaining'] === NULL => NULL,
      default => $shown['remaining'] < 0 ? 'over' : 'within',
    };
    return ['figures' => $figures, 'shown' => $shown, 'month' => $month, 'status' => $status];
  }

  /**
   * What a new sheet could take, else why it could take nothing.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account.
   * @param array<string, mixed> $figures
   *   Its figures.
   *
   * @return array{ready: ?int, proposal: ?array<string, mixed>, note: ?string}
   *   ready is the amount ready to bill; without open time it is 0, whatever
   *   the rate. note is `draft`, `unreleased` or NULL.
   */
  private function billing(Account $account, array $figures): array {
    $proposal = $this->sheets->proposal($account);
    $note = NULL;
    if ($proposal === NULL && $account->get('active')->value) {
      $kind = AccountValidation::feeKind($account);
      $waiting = array_filter($figures['parts'], static fn (array $fee): bool => !$fee['due'] && $fee['sheet'] === NULL);
      // A draft can hold a fixed fee's time without any of its fees.
      $drafted = $kind === NULL
        ? $this->hasDraft($account)
        : in_array('draft', array_column(array_column($figures['parts'], 'sheet'), 'state'), TRUE);
      $note = match (TRUE) {
        $drafted => 'draft',
        $waiting !== [] && $kind !== 'monthly' => 'unreleased',
        default => NULL,
      };
    }
    $ready = $figures['total']['ready_amount'] ?? ($figures['total']['ready_seconds'] === 0 ? 0 : NULL);
    return ['ready' => $ready, 'proposal' => $proposal, 'note' => $note];
  }

  /**
   * Whether the account has a draft billing sheet.
   */
  private function hasDraft(Account $account): bool {
    return (bool) $this->entities->getStorage('bb_track_billing_sheet')->getQuery()->accessCheck(FALSE)
      ->condition('account_id', $account->id())->condition('state', 'draft')->range(0, 1)->execute();
  }

  /**
   * The account's billing type.
   */
  private static function type(Account $account): string {
    return (string) $account->get('billing_type')->value;
  }

}
