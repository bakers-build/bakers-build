<?php

declare(strict_types=1);

namespace Drupal\bb_track\Controller;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_track\AccountFigures;
use Drupal\bb_track\AccountFormat;
use Drupal\bb_track\AccountPageTables;
use Drupal\bb_track\AccountValidation;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\WorkAssignments;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The project's Billing tab: its accounts, each row opening its page.
 *
 * It lays out AccountFigures::detail() and calculates nothing. The route asks
 * for the project's update access; the shell draws the header.
 */
final class AccountListController implements ContainerInjectionInterface {

  use StringTranslationTrait;

  /**
   * Constructs the controller.
   */
  public function __construct(
    private readonly WorkAssignments $assignments,
    private readonly AccountFigures $figures,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('bb_track.assignments'), $container->get('bb_track.account_figures'));
  }

  /**
   * The active accounts, default first, and the archived ones below.
   *
   * @return array<string, mixed>
   *   The page.
   */
  public function page(BbProjectInterface $bb_project): array {
    $accounts = $this->assignments->accounts((int) $bb_project->id());
    $active = array_filter($accounts, static fn (Account $account): bool => (bool) $account->get('active')->value);
    $archived = array_diff_key($accounts, $active);
    $rank = static fn (Account $account): array => [!$account->get('is_default')->value, $account->label()];
    usort($active, static fn (Account $a, Account $b): int => $rank($a) <=> $rank($b));
    $content = ['accounts' => $this->accounts($bb_project, $active)];
    if ($archived !== []) {
      $content['archived'] = $this->archived($bb_project, $archived);
    }
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:canvas',
      '#slots' => [
        'main' => [
          '#type' => 'component',
          '#component' => 'bb_theme:zone',
          '#props' => ['gap' => 'lg'],
          '#slots' => ['content' => $content],
        ],
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * The table of the active accounts, or why there is none.
   *
   * @param \Drupal\bb_core\Entity\BbProjectInterface $project
   *   The project.
   * @param list<\Drupal\bb_track\Entity\Account> $accounts
   *   The accounts in order.
   *
   * @return array<string, mixed>
   *   The zone.
   */
  private function accounts(BbProjectInterface $project, array $accounts): array {
    $table = [
      '#type' => 'component',
      '#component' => 'bb_theme:table',
      '#props' => [
        'variant' => 'report',
        'stack' => TRUE,
        'row_links' => TRUE,
        'columns' => [
          ['key' => 'account', 'label' => (string) $this->t('Account'), 'row_header' => TRUE],
          ['key' => 'type', 'label' => (string) $this->t('Type')],
          ['key' => 'terms', 'label' => (string) $this->t('Terms'), 'num' => TRUE],
          ['key' => 'recorded', 'label' => (string) $this->t('Recorded'), 'num' => TRUE],
          ['key' => 'left', 'label' => (string) $this->t('Budget left'), 'num' => TRUE],
          ['key' => 'mark', 'label' => '', 'num' => TRUE],
        ],
        'rows' => array_map(fn (Account $account): array => ['cells' => $this->cells($project, $account)], $accounts),
      ],
    ];
    $note = $accounts === []
      ? $this->t('This project has no active billing account. Create one to start booking time against it.')
      : $this->t("Each row opens the account's detail page: its budget, milestones or months, people and billing.");
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:zone',
      '#props' => ['inset' => 'none', 'gap' => 'sm', 'columns' => 1],
      '#slots' => [
        'heading' => ['#plain_text' => (string) $this->t('Billing accounts')],
        'content' => ($accounts === [] ? [] : ['table' => $table]) + [
          'note' => [
            '#type' => 'component',
            '#component' => 'bb_theme:text',
            '#props' => ['text' => (string) $note, 'size' => 'meta', 'tone' => 'light'],
          ],
        ],
      ],
    ];
  }

  /**
   * One account's cells.
   *
   * @return array<string, array<string, mixed>>
   *   The cells by column.
   */
  private function cells(BbProjectInterface $project, Account $account): array {
    $detail = $this->figures->detail($account);
    $month = match (AccountValidation::feeKind($account)) {
      'monthly' => TRUE,
      NULL => (bool) $account->get('budget_resets_monthly')->value,
      default => FALSE,
    };
    $about = implode(' · ', array_filter([
      $this->about($account, $detail),
      (string) $this->formatPlural($detail['tickets'], '1 ticket', '@count tickets'),
    ]));
    return [
      'account' => [
        'kind' => 'stack',
        'lines' => [[$this->link($project, $account)], [AccountPageTables::text($about, 'faint')]],
      ],
      'type' => AccountPageTables::badge(AccountFormat::fullType($account)) + ['appearance' => 'outline'],
      'terms' => AccountPageTables::text($this->terms($account, $detail), 'strong'),
      'recorded' => $this->recorded($detail, $account->get('billing_type')->value !== 'non_billable', $month),
      'left' => $this->left($detail, $month),
    ] + ($account->get('is_default')->value ? ['mark' => AccountPageTables::badge((string) $this->t('Default'))] : []);
  }

  /**
   * The link to an account's page, named after the account.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private function link(BbProjectInterface $project, Account $account): array {
    return [
      'kind' => 'link',
      'value' => (string) $account->label(),
      'url' => Url::fromRoute('bb_track.account_page', [
        'bb_project' => $project->uuid(),
        'bb_track_account' => $account->id(),
      ])->toString(),
      // The page holds forms, whose action a boosted fragment does not fill.
      'full_load' => TRUE,
    ];
  }

  /**
   * What the second line says about an account of this type.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account.
   * @param array<string, mixed> $detail
   *   Its figures.
   */
  private function about(Account $account, array $detail): string {
    if ($account->get('billing_type')->value === 'non_billable') {
      return (string) $this->t('Never billed');
    }
    $released = count(array_filter(array_column($detail['parts'], 'released')));
    return match (AccountValidation::feeKind($account)) {
      'monthly' => ucfirst(AccountFormat::months($account)),
      'single' => (string) ($released > 0 ? $this->t('Released') : $this->t('Not released')),
      'milestones' => (string) ($detail['parts'] === []
        ? $this->t('No milestones yet')
        : $this->formatPlural(count($detail['parts']), '1 milestone, @released released', '@count milestones, @released released', ['@released' => $released])),
      default => $detail['started'] === NULL ? '' : (string) $this->t('Since @date', ['@date' => AccountFormat::day($detail['started'])]),
    };
  }

  /**
   * The rate, the fee or the hours agreed.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account.
   * @param array<string, mixed> $detail
   *   Its figures.
   */
  private function terms(Account $account, array $detail): string {
    if ($account->get('billing_type')->value === 'non_billable') {
      return self::inUnit($detail['total']['budget'], $detail['unit']);
    }
    return match (AccountValidation::feeKind($account)) {
      'monthly' => (string) $this->t('@fee / month', ['@fee' => AccountFormat::money($detail['fee'])]),
      NULL => $detail['rate'] === NULL
        ? AccountFormat::UNKNOWN
        : (string) $this->t('@rate / h', ['@rate' => AccountFormat::money($detail['rate'])]),
      default => AccountFormat::money($detail['total']['budget']),
    };
  }

  /**
   * Recorded money over its hours; hours alone when nothing is billed.
   *
   * @param array<string, mixed> $detail
   *   The figures.
   * @param bool $billable
   *   Whether the account is billed.
   * @param bool $month
   *   Whether they are the current month's.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private function recorded(array $detail, bool $billable, bool $month): array {
    if ($detail['current'] === NULL) {
      return AccountPageTables::text(AccountFormat::UNKNOWN, 'strong');
    }
    $hours = AccountFormat::hours($detail['current']['recorded_seconds']);
    if ($billable) {
      return AccountPageTables::stack(AccountFormat::money($detail['current']['recorded_amount']), $this->period($hours, $month), 'strong');
    }
    return $month
      ? AccountPageTables::stack($hours, (string) $this->t('this month'), 'strong')
      : AccountPageTables::text($hours, 'strong');
  }

  /**
   * What is left of the budget, critical once it is exceeded.
   *
   * @param array<string, mixed> $detail
   *   The figures.
   * @param bool $month
   *   Whether they are the current month's.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private function left(array $detail, bool $month): array {
    $remaining = $detail['current']['remaining'] ?? NULL;
    $percent = $detail['current']['remaining_percent'] ?? NULL;
    if ($percent === NULL) {
      return AccountPageTables::text(AccountFormat::UNKNOWN, 'strong');
    }
    $share = $this->period(AccountFormat::left($percent), $month);
    return $remaining < 0
      ? AccountPageTables::stack(self::inUnit($remaining, $detail['unit']), $share, 'critical', 'critical')
      : AccountPageTables::stack(self::inUnit($remaining, $detail['unit']), $share, 'strong');
  }

  /**
   * A value, saying so when it is the current month's.
   */
  private function period(string $value, bool $month): string {
    return $month ? (string) $this->t('@value this month', ['@value' => $value]) : $value;
  }

  /**
   * Hours or money, unknown for NULL.
   */
  private static function inUnit(?int $value, ?string $unit): string {
    return $unit === 'hours' && $value !== NULL ? AccountFormat::shortHours($value) : AccountFormat::money($value);
  }

  /**
   * The archived accounts, collapsed.
   *
   * @param \Drupal\bb_core\Entity\BbProjectInterface $project
   *   The project.
   * @param array<int, \Drupal\bb_track\Entity\Account> $accounts
   *   The accounts.
   *
   * @return array<string, mixed>
   *   The component.
   */
  private function archived(BbProjectInterface $project, array $accounts): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:collapsible',
      '#props' => ['open' => FALSE],
      '#slots' => [
        'label' => ['#plain_text' => (string) $this->t('Archived accounts (@count)', ['@count' => count($accounts)])],
        'content' => [
          '#type' => 'component',
          '#component' => 'bb_theme:list',
          '#props' => [
            'layout' => 'cards',
            'spacing' => 'comfortable',
            'pattern' => ['headline' => ['name'], 'meta' => ['type'], 'right' => ['state']],
            'items' => array_map(fn (Account $account): array => [
              'cells' => [
                'name' => $this->link($project, $account),
                'type' => AccountPageTables::text(AccountFormat::fullType($account), 'faint'),
                'state' => ['kind' => 'badge', 'label' => (string) $this->t('Archived'), 'tone' => 'offline'],
              ],
            ], array_values($accounts)),
          ],
        ],
      ],
    ];
  }

}
