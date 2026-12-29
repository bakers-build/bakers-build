<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_track\Entity\Account;

/**
 * How the billing account list and page write money, hours, shares and days.
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
final class AccountFormat {

  /**
   * Stands for a value nobody knows, for lack of a rate or a budget.
   */
  public const string UNKNOWN = '—';

  /**
   * Cents as euros, with cents only when there are any; NULL is unknown.
   */
  public static function money(?int $cents): string {
    if ($cents === NULL) {
      return self::UNKNOWN;
    }
    // shortcut: EUR only, as BillingSheets; add a currency per account.
    return ($cents < 0 ? '−' : '') . '€' . number_format(abs($cents) / 100, $cents % 100 === 0 ? 0 : 2);
  }

  /**
   * Seconds as hours with one decimal, for columns read downwards.
   */
  public static function hours(int $seconds): string {
    return ($seconds < 0 ? '−' : '') . number_format(abs($seconds) / 3600, 1) . ' h';
  }

  /**
   * Seconds as hours, with a decimal only when it says something.
   */
  public static function shortHours(int $seconds): string {
    return str_replace('.0 h', ' h', self::hours($seconds));
  }

  /**
   * A whole share; one that rounds to nothing reads "under 1%".
   */
  public static function percent(float $percent): string {
    $rounded = (int) round(abs($percent));
    return $rounded === 0 && $percent !== 0.0 ? (string) new TranslatableMarkup('under 1%') : $rounded . '%';
  }

  /**
   * What is left of a budget: "21% left" or "2% over".
   */
  public static function left(float $percent): string {
    return (string) ($percent < 0
      ? new TranslatableMarkup('@share over', ['@share' => self::percent($percent)])
      : new TranslatableMarkup('@share left', ['@share' => self::percent($percent)]));
  }

  /**
   * A stored calendar day or month (YYYY-MM[-DD]) in a PHP date format.
   */
  public static function day(string $date, string $format = 'j M Y'): string {
    return (new \DateTimeImmutable(strlen($date) === 7 ? $date . '-01' : $date))->format($format);
  }

  /**
   * The message of an exceeded budget, NULL while it is not exceeded.
   *
   * @param array<string, mixed> $detail
   *   AccountFigures::detail().
   */
  public static function exceeded(array $detail): ?string {
    $remaining = (int) ($detail['current']['remaining'] ?? 0);
    if ($remaining >= 0) {
      return NULL;
    }
    $over = $detail['unit'] === 'hours' ? self::shortHours(abs($remaining)) : self::money(abs($remaining));
    return (string) new TranslatableMarkup('Budget exceeded by @amount', ['@amount' => $over]);
  }

  /**
   * The billing type in words.
   */
  public static function type(Account $account): string {
    return (string) match ($account->get('billing_type')->value) {
      'fixed_fee' => new TranslatableMarkup('Fixed fee'),
      'non_billable' => new TranslatableMarkup('Non-billable'),
      default => new TranslatableMarkup('Time & materials'),
    };
  }

  /**
   * The fee kind in words, NULL for an account without a fee.
   */
  public static function feeKind(Account $account): ?string {
    return match (AccountValidation::feeKind($account)) {
      'single' => (string) new TranslatableMarkup('Single'),
      'milestones' => (string) new TranslatableMarkup('Milestones'),
      'monthly' => (string) new TranslatableMarkup('Monthly'),
      default => NULL,
    };
  }

  /**
   * The billing type with its fee kind: "Fixed fee · Monthly".
   */
  public static function fullType(Account $account): string {
    return implode(' · ', array_filter([self::type($account), self::feeKind($account)]));
  }

  /**
   * The months of a monthly fee: "Aug 2026 – Jul 2027" or "since Aug 2026".
   */
  public static function months(Account $account): string {
    $first = self::day((string) $account->get('month_first')->value, 'M Y');
    $last = $account->get('month_last')->value;
    return $last
      ? $first . ' – ' . self::day($last, 'M Y')
      : (string) new TranslatableMarkup('since @month', ['@month' => $first]);
  }

}
