<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\bb_track\Entity\Account;

/**
 * Stateless content checks shared by every billing-account writer.
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
final class AccountValidation {

  /**
   * The billing-term fields, written together by WorkAssignments.
   */
  public const array TERMS = [
    'billing_type',
    'budget_kind',
    'budget_value',
    'budget_resets_monthly',
    'fixed_fee',
    'hourly_rate',
    'fee_kind',
    'fee_planned',
    'month_first',
    'month_last',
  ];

  /**
   * Amount fields and their lower bound: exclusive when TRUE.
   */
  private const array AMOUNTS = ['budget_value' => TRUE, 'fixed_fee' => TRUE, 'hourly_rate' => FALSE];

  /**
   * Field labels used in the messages.
   */
  private const array LABELS = [
    'budget_kind' => 'budget',
    'budget_value' => 'budget value',
    'budget_resets_monthly' => 'monthly budget reset',
    'fixed_fee' => 'fixed fee',
    'hourly_rate' => 'hourly rate',
    'fee_kind' => 'fee kind',
    'fee_planned' => 'planned billing date',
    'month_first' => 'first month',
    'month_last' => 'last month',
  ];

  /**
   * Per type, or fee kind of a fixed fee: its name and what it may carry.
   */
  private const array SHAPES = [
    'time_material' => ['Time & Materials', ['budget_kind', 'budget_value', 'budget_resets_monthly', 'hourly_rate']],
    'non_billable' => ['Non-Billable', ['budget_kind', 'budget_value', 'budget_resets_monthly']],
    'single' => ['Single fee', [...self::FIXED, 'fixed_fee', 'fee_planned']],
    'milestones' => ['Milestones', self::FIXED],
    'monthly' => ['Monthly fee', [...self::FIXED, 'fixed_fee', 'month_first', 'month_last']],
  ];

  /**
   * What every fixed fee may carry.
   */
  private const array FIXED = ['fee_kind', 'budget_kind', 'budget_value', 'budget_resets_monthly', 'hourly_rate'];

  /**
   * What must be set, with its message.
   */
  private const array REQUIRED = [
    'single' => ['fixed_fee' => 'Enter the fixed fee.'],
    'monthly' => ['fixed_fee' => 'Enter the fee per month.', 'month_first' => 'Enter the first month.'],
  ];

  /**
   * Validates name, optional external ID and terms before configuration writes.
   */
  public static function values(array $values): string {
    if (array_diff(array_keys($values), ['name', 'external_id', 'active', ...self::TERMS])) {
      throw new \InvalidArgumentException('Unknown billing-account field.');
    }
    self::types($values);
    $name = trim($values['name']);
    if ($name === '' || mb_strlen($name) > 255) {
      throw new \InvalidArgumentException('Enter a name.');
    }
    if (isset($values['external_id']) && mb_strlen($values['external_id']) > 255) {
      throw new \InvalidArgumentException('External ID must be 255 characters or fewer.');
    }
    return $name;
  }

  /**
   * Rejects coercion of configuration values at the application boundary.
   */
  private static function types(array $values): void {
    if (!is_string($values['name'] ?? NULL)) {
      throw new \InvalidArgumentException('Billing account name must be text.');
    }
    if (isset($values['external_id']) && !is_string($values['external_id'])) {
      throw new \InvalidArgumentException('Billing account external ID must be text.');
    }
    if (isset($values['active']) && !is_bool($values['active'])) {
      throw new \InvalidArgumentException('Billing account flags must be boolean.');
    }
    self::termTypes($values);
  }

  /**
   * Rejects coerced billing terms: text lists and amounts, a boolean reset.
   */
  private static function termTypes(array $values): void {
    if (isset($values['budget_resets_monthly']) && !is_bool($values['budget_resets_monthly'])) {
      throw new \InvalidArgumentException('Billing account flags must be boolean.');
    }
    foreach (array_diff(self::TERMS, ['budget_resets_monthly']) as $name) {
      if (isset($values[$name]) && !is_string($values[$name])) {
        throw new \InvalidArgumentException(isset(self::AMOUNTS[$name])
          ? 'Billing account amounts must be numbers.'
          : 'Billing account type, budget, fee kind and dates must be text.');
      }
    }
  }

  /**
   * Checks the billing terms against their type.
   *
   * @param array<string, mixed> $terms
   *   The TERMS; NULL or absent, FALSE reset and kind `none` mean unset.
   *
   * @return array<string, string>
   *   Messages keyed by field name, in field order; empty when valid.
   */
  public static function terms(array $terms): array {
    $type = $terms['billing_type'] ?? NULL;
    if (!in_array($type, ['time_material', 'fixed_fee', 'non_billable'], TRUE)) {
      return ['billing_type' => 'Choose Time & Materials, Fixed Fee or Non-Billable.'];
    }
    $kind = $terms['budget_kind'] ?? NULL;
    if (!in_array($kind, ['none', 'hours', 'amount'], TRUE)) {
      return ['budget_kind' => 'Choose no budget, hours or amount.'];
    }
    $shape = $type === 'fixed_fee' ? ($terms['fee_kind'] ?? 'single') : $type;
    if (!isset(self::SHAPES[$shape])) {
      return ['fee_kind' => 'Choose a single fee, milestones or a monthly fee.'];
    }
    // A client that knows no fee kind leaves Single behind; the storage
    // clears it.
    if ($type !== 'fixed_fee' && ($terms['fee_kind'] ?? NULL) === 'single') {
      unset($terms['fee_kind']);
    }
    $set = array_keys(array_filter(
      array_intersect_key($terms, self::LABELS),
      static fn (mixed $value): bool => !in_array($value, [NULL, FALSE, 'none'], TRUE),
    ));
    $errors = self::shape($shape, $set) + self::budget($type, $kind, $set) + self::bounds($terms) + self::dates($terms);
    // Field order, so the guard's first message is deterministic.
    return array_intersect_key(array_merge(array_fill_keys(self::TERMS, ''), $errors), $errors);
  }

  /**
   * The fee kind of a fixed-fee account; NULL for every other type.
   */
  public static function feeKind(Account $billing_account): ?string {
    return $billing_account->get('billing_type')->value === 'fixed_fee' ? $billing_account->get('fee_kind')->value ?? 'single' : NULL;
  }

  /**
   * The given terms on top of the stored ones that still fit the new kind.
   *
   * @param array<string, mixed> $stored
   *   All stored TERMS.
   * @param array<string, mixed> $given
   *   The terms to write; kept as given, so terms() can refuse them.
   *
   * @return array<string, mixed>
   *   All TERMS.
   */
  public static function merge(array $stored, array $given): array {
    $terms = $given + $stored;
    $shape = $terms['billing_type'];
    if ($shape === 'fixed_fee') {
      $shape = $terms['fee_kind'] ?? 'single';
    }
    // An unknown type or kind keeps all terms; terms() refuses it.
    $foreign = array_diff(self::TERMS, ['billing_type'], self::SHAPES[$shape][1] ?? self::TERMS, array_keys($given));
    $empty = ['budget_kind' => 'none', 'budget_resets_monthly' => FALSE];
    foreach ($foreign as $name) {
      $terms[$name] = $empty[$name] ?? NULL;
    }
    return $terms;
  }

  /**
   * The terms that differ from the stored ones; amounts compare as numbers.
   *
   * @param array<string, mixed> $terms
   *   The new TERMS.
   * @param array<string, mixed> $stored
   *   All stored TERMS.
   *
   * @return list<string>
   *   Names of the changed terms.
   */
  public static function changed(array $terms, array $stored): array {
    return array_keys(array_filter(
      $terms,
      static fn (mixed $value, string $name): bool => is_numeric($value) && is_numeric($stored[$name])
        ? (float) $value !== (float) $stored[$name]
        : $value !== $stored[$name],
      ARRAY_FILTER_USE_BOTH,
    ));
  }

  /**
   * Why a milestone fee is no valid amount, or NULL.
   */
  public static function feeError(mixed $fee): ?string {
    $error = $fee === NULL ? ' is missing.' : self::amountError($fee, TRUE);
    return $error === NULL ? NULL : 'Milestone fee' . $error;
  }

  /**
   * What the type or fee kind may not carry, and what it lacks.
   *
   * @param string $shape
   *   A key of SHAPES.
   * @param list<string> $set
   *   The terms carrying a value.
   *
   * @return array<string, string>
   *   Messages keyed by field name.
   */
  private static function shape(string $shape, array $set): array {
    [$label, $allowed] = self::SHAPES[$shape];
    $errors = [];
    foreach (array_diff($set, $allowed) as $name) {
      $errors[$name] = $label . ' accounts carry no ' . self::LABELS[$name] . '.';
    }
    return $errors + array_diff_key(self::REQUIRED[$shape] ?? [], array_flip($set));
  }

  /**
   * The rules between budget kind, value and monthly reset.
   *
   * @param string $type
   *   The billing type.
   * @param string $kind
   *   The budget kind.
   * @param list<string> $set
   *   The terms carrying a value.
   *
   * @return array<string, string>
   *   Messages keyed by field name.
   */
  private static function budget(string $type, string $kind, array $set): array {
    $budget = $kind !== 'none';
    $errors = [];
    if ($type === 'non_billable' && $kind === 'amount') {
      $errors['budget_kind'] = 'The budget of a Non-Billable account is in hours.';
    }
    if ($budget !== in_array('budget_value', $set, TRUE)) {
      $errors['budget_value'] = $budget ? 'Enter the budget value.' : 'Choose hours or amount for the budget value.';
    }
    if (in_array('budget_resets_monthly', $set, TRUE) && !($type === 'fixed_fee' ? $kind === 'hours' : $budget)) {
      $errors['budget_resets_monthly'] = $type === 'fixed_fee' ? 'A monthly reset needs an hours budget.' : 'A monthly reset needs a budget.';
    }
    return $errors;
  }

  /**
   * Rejects a planned date or month that does not exist, or ends too early.
   *
   * @param array<string, mixed> $terms
   *   The terms.
   *
   * @return array<string, string>
   *   Messages keyed by field name.
   */
  private static function dates(array $terms): array {
    $errors = [];
    foreach ([
      'fee_planned' => ['Y-m-d', 'YYYY-MM-DD'],
      'month_first' => ['Y-m', 'YYYY-MM'],
      'month_last' => ['Y-m', 'YYYY-MM'],
    ] as $name => [$format, $shown]) {
      $value = $terms[$name] ?? NULL;
      if ($value === NULL) {
        continue;
      }
      $date = \DateTimeImmutable::createFromFormat('!' . $format, (string) $value);
      if ($date === FALSE || $date->format($format) !== $value) {
        $errors[$name] = ucfirst(self::LABELS[$name]) . ' must be written as ' . $shown . '.';
      }
    }
    if ($errors === [] && isset($terms['month_first'], $terms['month_last']) && $terms['month_last'] < $terms['month_first']) {
      $errors['month_last'] = 'The last month is before the first.';
    }
    return $errors;
  }

  /**
   * The stored terms of an account, in the shape terms() reads.
   *
   * @return array<string, mixed>
   *   The TERMS.
   */
  public static function termsOf(Account $billing_account): array {
    $terms = [];
    foreach (self::TERMS as $name) {
      $terms[$name] = $billing_account->get($name)->value;
    }
    if ($terms['billing_type'] === 'fixed_fee') {
      // Clients that know no fee kind leave it empty; that is Single.
      $terms['fee_kind'] ??= 'single';
    }
    $terms['budget_resets_monthly'] = (bool) $terms['budget_resets_monthly'];
    return $terms;
  }

  /**
   * Rejects amounts that are not two-decimal numbers or out of range.
   *
   * @param array<string, mixed> $terms
   *   The terms.
   *
   * @return array<string, string>
   *   Messages keyed by field name.
   */
  private static function bounds(array $terms): array {
    $errors = [];
    foreach (self::AMOUNTS as $name => $exclusive) {
      $error = self::amountError($terms[$name] ?? NULL, $exclusive);
      if ($error !== NULL) {
        $errors[$name] = ucfirst(self::LABELS[$name]) . $error;
      }
    }
    return $errors;
  }

  /**
   * Why an amount is invalid, as a message tail, or NULL when it is valid.
   *
   * The decimal(12,2) column would otherwise round or overflow after the
   * check. JSON:API may carry a JSON number.
   */
  private static function amountError(mixed $value, bool $exclusive): ?string {
    $value = is_int($value) || is_float($value) ? (string) $value : $value;
    return match (TRUE) {
      $value === NULL => NULL,
      !is_string($value) || !preg_match('/^-?\d+(\.\d{1,2})?$/', $value) => ' must be a number with at most two decimals.',
      abs((float) $value) >= 1e10 => ' is too large.',
      $exclusive && (float) $value <= 0 => ' must be greater than zero.',
      (float) $value < 0 => ' cannot be negative.',
      default => NULL,
    };
  }

}
