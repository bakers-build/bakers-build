<?php

declare(strict_types=1);

namespace Drupal\bb_track\Controller;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_track\AccountChart;
use Drupal\bb_track\AccountFigures;
use Drupal\bb_track\AccountFormat;
use Drupal\bb_track\AccountPageTables;
use Drupal\bb_track\AccountValidation;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Form\AccountReleaseForm;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The page of one billing account.
 *
 * It lays out AccountFigures::detail() and calculates nothing. The route asks
 * for the project's update access; the shell draws the header.
 */
final class AccountPageController implements ContainerInjectionInterface {

  use StringTranslationTrait;

  /**
   * Constructs the controller.
   */
  public function __construct(
    private readonly AccountFigures $figures,
    private readonly AccountPageTables $tables,
    private readonly FormBuilderInterface $forms,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('bb_track.account_figures'),
      $container->get('bb_track.account_page_tables'),
      $container->get('form_builder'),
    );
  }

  /**
   * The account's name.
   */
  public function title(Account $bb_track_account): string {
    return (string) $bb_track_account->label();
  }

  /**
   * Key figures, course, months or fees, people and the panel.
   *
   * @return array<string, mixed>
   *   The page.
   */
  public function page(BbProjectInterface $bb_project, Account $bb_track_account): array {
    if ((int) $bb_track_account->get('project_id')->target_id !== (int) $bb_project->id()) {
      throw new NotFoundHttpException('No such billing account in this project.');
    }
    $detail = $this->figures->detail($bb_track_account);
    $kind = AccountValidation::feeKind($bb_track_account);
    $billable = $bb_track_account->get('billing_type')->value !== 'non_billable';
    $people = $detail['people'] === [] ? $this->sentence((string) $this->t('No time recorded yet.')) : $this->tables->people($detail);
    $blocks = $kind === NULL
      ? $this->budgetBlocks($bb_track_account, $detail, $billable)
      : $this->feeBlocks($bb_track_account, $detail, $kind);
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:canvas',
      '#props' => ['inspector_width' => 'wide'],
      '#slots' => [
        'main' => $blocks + ['people' => self::zone((string) $this->t('People'), $people)],
        'inspector' => [
          '#type' => 'component',
          '#component' => 'bb_theme:inspector',
          '#props' => ['surface' => TRUE, 'label' => (string) $this->t('Properties')],
          '#slots' => [
            'rows' => [
              'properties' => self::zone((string) $this->t('Properties'), self::rows($this->properties($bb_project, $bb_track_account, $detail))),
            ] + ($billable ? [
              'billing' => self::zone((string) $this->t('Billing'), self::rows($this->billing($detail, $kind))),
            ] : []),
          ],
        ],
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Key figures, course and months of an account without a fee.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account.
   * @param array<string, mixed> $detail
   *   The figures.
   * @param bool $billable
   *   Whether the account is billed.
   *
   * @return array<string, array<string, mixed>>
   *   The blocks.
   */
  private function budgetBlocks(Account $account, array $detail, bool $billable): array {
    $tiles = $this->budgetTiles($detail, $billable, (bool) $account->get('budget_resets_monthly')->value);
    return [
      'figures' => self::zone(NULL, $tiles, ['gap' => 'md', 'columns' => 4]),
      'chart' => $billable ? AccountChart::build($detail, $this->t('Budget')) : [],
      'months' => $this->months($detail, $billable),
    ];
  }

  /**
   * Key figures, fees and course of a fixed-fee account.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account.
   * @param array<string, mixed> $detail
   *   The figures.
   * @param string $kind
   *   The fee kind.
   *
   * @return array<string, array<string, mixed>>
   *   The blocks.
   */
  private function feeBlocks(Account $account, array $detail, string $kind): array {
    return [
      'figures' => self::zone(NULL, $this->feeTiles($detail, $kind), ['gap' => 'md', 'columns' => 4]),
      'fees' => $this->fees($account, $detail, $kind),
      'chart' => $detail['course'] === NULL
        ? []
        : AccountChart::build($detail, $kind === 'single' ? $this->t('Fee') : $this->t('Budget')),
    ];
  }

  /**
   * The key figures against an optional budget.
   *
   * @param array<string, mixed> $detail
   *   The figures.
   * @param bool $billable
   *   Whether the account is billed.
   * @param bool $resets
   *   Whether the budget is one month's.
   *
   * @return list<array<string, mixed>>
   *   The tiles.
   */
  private function budgetTiles(array $detail, bool $billable, bool $resets): array {
    $total = $detail['current'];
    $hours = $detail['unit'] === 'hours';
    $rate = $detail['rate'];
    $no_budget = (string) $this->t('No budget');
    $budget_detail = match (TRUE) {
      $total['budget'] === NULL => $no_budget,
      !$billable => (string) $this->t('Hours, never billed'),
      $rate === NULL => (string) $this->t('No rate'),
      $hours => AccountFormat::money($total['budget_amount']),
      default => $this->atRate($total['budget_seconds'], $rate),
    };
    $tiles = [
      self::tile($resets ? $this->t('Budget per month') : $this->t('Budget'), $this->inUnit($total['budget'], $hours), $budget_detail),
      $this->recordedTile($detail, $resets),
      $this->remainingTile($detail, $resets, $total['budget'] === NULL ? $no_budget : (string) $this->t('No rate')),
    ];
    if ($billable) {
      $tiles[] = self::tile($this->t('Ready to bill'), AccountFormat::money($total['ready_amount']), (string) $this->t('@hours not yet billed', [
        '@hours' => AccountFormat::shortHours($total['ready_seconds']),
      ]));
    }
    return $tiles;
  }

  /**
   * The key figures against the fees.
   *
   * @param array<string, mixed> $detail
   *   The figures.
   * @param string $kind
   *   The fee kind.
   *
   * @return list<array<string, mixed>>
   *   The tiles.
   */
  private function feeTiles(array $detail, string $kind): array {
    $monthly = $kind === 'monthly';
    $budget = AccountFormat::money($detail['total']['budget']);
    $fee = match ($kind) {
      'monthly' => self::tile($this->t('Fee per month'), AccountFormat::money($detail['fee']), $detail['term'] === NULL
        ? (string) $this->t('Open-ended')
        : (string) $this->formatPlural($detail['term']['months'], '1 month · @total', '@count months · @total', [
          '@total' => AccountFormat::money($detail['term']['amount']),
        ])),
      'milestones' => self::tile($this->t('Budget'), $budget, (string) ($detail['parts'] === []
        ? $this->t('No milestones yet')
        : $this->formatPlural(count($detail['parts']), 'Sum of 1 milestone', 'Sum of @count milestones'))),
      default => self::tile($this->t('Fee'), $budget, (string) $this->t('Single fee')),
    };
    $missing = match (TRUE) {
      $detail['current'] === NULL => $this->t('No fee this month'),
      $detail['current']['budget'] === NULL => $this->t('No budget'),
      default => $this->t('No rate'),
    };
    return [
      $fee,
      $this->recordedTile($detail, $monthly),
      $this->remainingTile($detail, $monthly, (string) $missing),
      self::tile($this->t('Ready to bill'), AccountFormat::money($detail['total']['ready_amount']), $this->readyFees($detail, $kind)),
    ];
  }

  /**
   * What the recorded time cost, or its hours when the budget counts those.
   *
   * @param array<string, mixed> $detail
   *   The figures.
   * @param bool $month
   *   Whether they are the current month's.
   *
   * @return array<string, mixed>
   *   The tile.
   */
  private function recordedTile(array $detail, bool $month): array {
    $label = $month ? $this->t('Recorded in @month', ['@month' => AccountFormat::day($detail['today'], 'F')]) : $this->t('Recorded');
    if ($detail['current'] === NULL) {
      return self::tile($label, AccountFormat::UNKNOWN, (string) $this->t('No fee this month'));
    }
    ['recorded_seconds' => $seconds, 'recorded_amount' => $amount] = $detail['current'];
    if ($amount === NULL) {
      return self::tile($label, AccountFormat::shortHours($seconds), (string) $this->t('No rate'));
    }
    return $detail['unit'] === 'hours'
      ? self::tile($label, AccountFormat::shortHours($seconds), AccountFormat::money($amount))
      : self::tile($label, AccountFormat::money($amount), $this->atRate($seconds, $detail['rate']));
  }

  /**
   * What is left, critical once the budget is exceeded.
   *
   * @param array<string, mixed> $detail
   *   The figures.
   * @param bool $month
   *   Whether they are the current month's.
   * @param string $missing
   *   Why the value is unknown, if it is.
   *
   * @return array<string, mixed>
   *   The tile.
   */
  private function remainingTile(array $detail, bool $month, string $missing): array {
    $label = $month ? $this->t('Remaining in @month', ['@month' => AccountFormat::day($detail['today'], 'F')]) : $this->t('Remaining');
    $remaining = $detail['current']['remaining'] ?? NULL;
    $percent = $detail['current']['remaining_percent'] ?? NULL;
    return self::tile(
      $label,
      $this->inUnit($remaining, $detail['unit'] === 'hours'),
      $percent === NULL ? $missing : AccountFormat::left($percent),
      $remaining < 0 ? 'critical' : NULL,
    );
  }

  /**
   * Which fees are ready to bill.
   *
   * @param array<string, mixed> $detail
   *   The figures.
   * @param string $kind
   *   The fee kind.
   */
  private function readyFees(array $detail, string $kind): string {
    $ready = array_values(array_filter($detail['parts'], static fn (array $part): bool => $part['ready_amount'] > 0));
    if ($kind === 'monthly') {
      return match (count($ready)) {
        0 => (string) $this->t('No ended month open'),
        1 => AccountFormat::day($ready[0]['label'], 'F Y'),
        default => (string) $this->t('@count months', ['@count' => count($ready)]),
      };
    }
    if ($kind === 'single') {
      return $this->tables->feeStatus($detail['parts'][0], $kind) ?? (string) $this->t('Release once accepted');
    }
    return match (count($ready)) {
      0 => (string) $this->t('No milestone ready to bill'),
      1 => (string) $this->t('1 milestone, @status', [
        '@status' => lcfirst((string) $this->tables->feeStatus($ready[0], $kind)),
      ]),
      default => (string) $this->t('@count milestones', ['@count' => count($ready)]),
    };
  }

  /**
   * The months of an account without a fee.
   *
   * @param array<string, mixed> $detail
   *   The figures.
   * @param bool $billable
   *   Whether the account is billed.
   *
   * @return array<string, mixed>
   *   The zone.
   */
  private function months(array $detail, bool $billable): array {
    $table = $detail['months'] === [] ? $this->sentence((string) $this->t('No time recorded yet.')) : $this->tables->months($detail, $billable);
    return self::zone((string) $this->t('Months'), [
      // Two short columns read better in half the width.
      'table' => $billable ? $table : self::zone(NULL, [$table], ['columns' => 2]),
      'note' => $billable ? [] : $this->sentence((string) $this->t('Time on a non-billable account is never billed and has no rate. The budget is in hours; red marks only an exceeded budget.')),
    ]);
  }

  /**
   * The fees with what they mean.
   *
   * Always in the form, also when no fee can be released: a page loaded before
   * that changed then gets the reason.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account.
   * @param array<string, mixed> $detail
   *   The figures.
   * @param string $kind
   *   The fee kind.
   *
   * @return array<string, mixed>
   *   The zone.
   */
  private function fees(Account $account, array $detail, string $kind): array {
    $table = $this->tables->fees($detail, $kind, (bool) $account->get('active')->value);
    [$heading, $note] = match ($kind) {
      'monthly' => [
        $this->t('Months'),
        $this->t("Each month is ready to bill once it has ended, without a release. The fee is the month's budget and is billed unchanged; red marks a month whose recorded time exceeded it."),
      ],
      'milestones' => [
        $this->t('Milestones'),
        $this->t('A milestone is ready to bill once you release it, after the customer has accepted the work package. The planned date orders the plan; it does not make a milestone billable.'),
      ],
      default => [
        $this->t('Fee'),
        $this->t('The fee is ready to bill as one amount once you release it, after the customer has accepted the project. Recorded time measures use against the fee; it is not billed.'),
      ],
    };
    return self::zone((string) $heading, [
      'table' => $this->forms->getForm(AccountReleaseForm::class, $account, $table),
      'note' => $this->sentence((string) $note),
    ]);
  }

  /**
   * What the account is, as label and value.
   *
   * @param \Drupal\bb_core\Entity\BbProjectInterface $project
   *   The project.
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account.
   * @param array<string, mixed> $detail
   *   The figures.
   *
   * @return list<array{0: \Stringable, 1: string, 2?: string}>
   *   The rows, with the emphasis of a quiet value.
   */
  private function properties(BbProjectInterface $project, Account $account, array $detail): array {
    $kind = AccountValidation::feeKind($account);
    $resets = (bool) $account->get('budget_resets_monthly')->value;
    $billable = $account->get('billing_type')->value !== 'non_billable';
    $budget = $this->inUnit($detail['total']['budget'], $detail['unit'] === 'hours');
    $rows = [
      [$this->t('Group'), (string) ($project->get('group_id')->entity?->label() ?? AccountFormat::UNKNOWN)],
      [$this->t('Project'), (string) $project->label()],
      [$this->t('Type'), AccountFormat::type($account)],
    ];
    if ($kind !== NULL) {
      $rows[] = [$this->t('Fee'), (string) AccountFormat::feeKind($account)];
    }
    if ($billable) {
      $rows[] = [$this->t('Hourly rate'), AccountFormat::money($detail['rate'])];
    }
    $budget = (string) match ($kind) {
      'single' => $this->t('The fee, @fee', ['@fee' => $budget]),
      'milestones' => $this->t('From milestones'),
      'monthly' => $this->t('@fee per month', ['@fee' => AccountFormat::money($detail['fee'])]),
      default => $budget,
    };
    $rows[] = [$this->t('Budget'), $budget];
    if ($kind === NULL) {
      $rows[] = [$this->t('Resets'), (string) ($resets ? $this->t('Every month') : $this->t('Never'))];
    }
    $rows[] = [$this->t('Default'), (string) ($account->get('is_default')->value ? $this->t('Yes') : $this->t('No'))];
    $rows[] = [$this->t('External ID'), (string) $account->get('external_id')->value ?: AccountFormat::UNKNOWN, 'faint'];
    return $rows;
  }

  /**
   * What is ready and billed, and the next or last step.
   *
   * @param array<string, mixed> $detail
   *   The figures.
   * @param string|null $kind
   *   The fee kind.
   *
   * @return list<array{\Stringable, string}>
   *   The rows.
   */
  private function billing(array $detail, ?string $kind): array {
    $open = array_filter($detail['parts'], fn (array $part): bool => $this->tables->feeStatus($part, (string) $kind) === NULL);
    $next = reset($open);
    $last = $detail['last_sheet'];
    $current = $detail['current']['label'] ?? NULL;
    return [
      [$this->t('Ready to bill'), AccountFormat::money($detail['total']['ready_amount'])],
      [$this->t('Billed'), AccountFormat::money($detail['billed'])],
      match ($kind) {
        'single' => [
          $this->t('Fee'),
          $this->tables->feeStatus($detail['parts'][0], $kind) ?? (string) $this->t('Not released'),
        ],
        'milestones' => [
          $this->t('Next to release'),
          $next ? AccountFormat::money($next['amount']) . ' · ' . $next['label'] : AccountFormat::UNKNOWN,
        ],
        'monthly' => [
          $this->t('Next month'),
          $current === NULL ? AccountFormat::UNKNOWN : AccountFormat::day($current, 'F') . ' · ' . AccountPageTables::billableFrom($current),
        ],
        default => [
          $this->t('Last sheet'),
          $last === NULL ? AccountFormat::UNKNOWN : $last['number'] . ' · ' . self::span($last['from'], $last['to']),
        ],
      },
    ];
  }

  /**
   * The months a period covers: "Oct" or "Aug–Oct".
   */
  private static function span(string $from, string $to): string {
    $months = array_unique([AccountFormat::day($from, 'M'), AccountFormat::day($to, 'M')]);
    return implode('–', $months);
  }

  /**
   * Hours or money, unknown for NULL.
   */
  private function inUnit(?int $value, bool $hours): string {
    return $hours && $value !== NULL ? AccountFormat::shortHours($value) : AccountFormat::money($value);
  }

  /**
   * Hours at the hourly rate.
   */
  private function atRate(?int $seconds, int $rate): string {
    return $seconds === NULL ? AccountFormat::UNKNOWN : (string) $this->t('@hours at @rate', [
      '@hours' => AccountFormat::shortHours($seconds),
      '@rate' => AccountFormat::money($rate),
    ]);
  }

  /**
   * One key figure.
   *
   * @return array<string, mixed>
   *   The component.
   */
  private static function tile(\Stringable $label, string $value, string $detail, ?string $tone = NULL): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:stat-tile',
      '#props' => [
        'size' => 'plain',
        'label' => (string) $label,
        'value' => $value,
        'detail' => $detail,
        'source' => 'bb_track.account_figures',
      ] + ($tone === NULL ? [] : ['tone' => $tone]),
    ];
  }

  /**
   * A quiet sentence.
   *
   * @return array<string, mixed>
   *   The component.
   */
  private function sentence(string $text): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:text',
      '#props' => ['text' => $text, 'size' => 'meta', 'tone' => 'light'],
    ];
  }

  /**
   * The panel's property rows.
   *
   * @param list<array{0: \Stringable, 1: string, 2?: string}> $rows
   *   Label, value and its emphasis.
   *
   * @return array<string, mixed>
   *   The component.
   */
  private static function rows(array $rows): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:list',
      '#props' => [
        'layout' => 'plain',
        'label_width' => 'wide',
        'items' => array_map(static fn (array $row): array => [
          'cells' => [
            'label' => ['kind' => 'text', 'value' => (string) $row[0], 'emphasis' => 'faint'],
            'value' => ['kind' => 'text', 'value' => $row[1]] + (isset($row[2]) ? ['emphasis' => $row[2]] : []),
          ],
        ], $rows),
      ],
    ];
  }

  /**
   * A block of the page.
   *
   * @param string|null $heading
   *   Its heading.
   * @param array<array-key, mixed> $content
   *   The content.
   * @param array<string, mixed> $props
   *   Zone props that differ.
   *
   * @return array<string, mixed>
   *   The component.
   */
  private static function zone(?string $heading, array $content, array $props = []): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:zone',
      '#props' => $props + ['inset' => 'none', 'gap' => 'sm', 'columns' => 1],
      '#slots' => ($heading === NULL ? [] : ['heading' => ['#plain_text' => $heading]]) + ['content' => $content],
    ];
  }

}
