<?php

declare(strict_types=1);

namespace Drupal\bb_track\Statistics;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Template\Attribute;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Form\OverlayTrigger;
use Drupal\bb_core\Plugin\Field\FieldFormatter\PersonIdentityTrait;
use Drupal\bb_track\BillingSheets;
use Drupal\bb_track\Entity\BillingSheet;
use Symfony\Component\HttpFoundation\Request;

/**
 * One billing sheet: its state and actions, figures, tickets and properties.
 */
final class BillingSheetDetailPage {

  use PersonIdentityTrait;
  use StringTranslationTrait;

  public function __construct(
    private readonly BillingSheets $sheets,
    private readonly BillingSheetProperties $properties,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * Builds the page.
   *
   * @return array<string, mixed>
   *   The page render array.
   */
  public function build(BillingSheet $sheet, BbWorkspaceInterface $workspace, Request $request): array {
    $read = $this->sheets->read($sheet);
    $worklogs = array_sum(array_map(static fn(array $person): int => count($person['rows']), $read['persons']));
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:canvas',
      '#slots' => [
        'main' => [
          'actions' => $this->zone([
            'state' => [
              '#type' => 'component',
              '#component' => 'bb_theme:badge',
              '#props' => ['size' => 'lg'] + BillingSheetFormat::state($read['state']),
            ],
          ] + $this->actions($sheet, $workspace, $read['state'], $request) + [
            'effect' => [
              '#type' => 'component',
              '#component' => 'bb_theme:text',
              '#props' => [
                'text' => $this->effect($read, $worklogs),
                'size' => 'meta',
                'tone' => 'faint',
              ],
            ],
          ], ['inset' => 'none', 'direction' => 'row', 'gap' => 'sm', 'align' => 'middle']),
          'figures' => $this->zone(
            $this->figures($read, $worklogs),
            ['inset' => 'none', 'direction' => 'row', 'gap' => 'section'],
          ),
          'tickets' => $this->zone($this->table($read), ['inset' => 'none', 'gap' => 'sm'], (string) $this->t('Tickets')),
        ],
        'inspector' => $this->properties->build($read),
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * The line under the page title: the account and what the sheet covers.
   */
  public function subline(BillingSheet $sheet): string {
    $read = $this->sheets->read($sheet);
    return $read['account']['name'] . ' · ' . BillingSheetFormat::covers($read);
  }

  /**
   * The way back: Insights › Billing sheets.
   *
   * @return array<string, mixed>
   *   The `bb_theme:breadcrumb` render array.
   */
  public function breadcrumb(BbWorkspaceInterface $workspace): array {
    $url = static fn(string $route): string => Url::fromRoute($route, ['bb_workspace' => $workspace->get('slug')->value])->toString();
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:breadcrumb',
      '#props' => [
        'items' => [
          ['label' => (string) $this->t('Insights'), 'url' => $url('bb_core.workspace.insights')],
          ['label' => (string) $this->t('Billing sheets'), 'url' => $url('bb_track.workspace.billing_sheets')],
        ],
      ],
    ];
  }

  /**
   * The Bill and Void buttons the sheet's state and the viewer allow.
   *
   * @return array<string, mixed>
   *   The buttons; each opens its confirm dialog.
   */
  private function actions(BillingSheet $sheet, BbWorkspaceInterface $workspace, string $state, Request $request): array {
    if ($state === 'voided' || !$this->sheets->mayManage($this->currentUser, $workspace)) {
      return [];
    }
    $offered = ['bill' => [$this->t('Bill'), 'primary'], 'void' => [$this->t('Void'), 'danger']];
    if ($state !== 'draft') {
      unset($offered['bill']);
    }
    $buttons = [];
    foreach ($offered as $action => [$label, $variant]) {
      $url = Url::fromRoute('bb_track.billing_sheet.' . $action, [
        'bb_workspace' => $workspace->get('slug')->value,
        'bb_track_billing_sheet' => $sheet->uuid(),
      ]);
      $buttons[$action] = [
        '#type' => 'component',
        '#component' => 'bb_theme:button',
        '#props' => [
          'label' => (string) $label,
          'href' => $url->toString(),
          'variant' => $variant,
          'attributes' => new Attribute(OverlayTrigger::attributes($url, $request)),
        ],
        '#attached' => ['library' => ['core/drupal.htmx']],
      ];
    }
    return $buttons;
  }

  /**
   * What billing or voiding does to the sheet's worklogs or fees.
   *
   * @param array<string, mixed> $read
   *   The sheet's read().
   * @param int $worklogs
   *   The number of its worklogs.
   */
  private function effect(array $read, int $worklogs): string {
    $state = $read['state'];
    $fees = $read['fees'] !== [];
    return (string) match (TRUE) {
      $state === 'voided' => $this->t('This sheet is voided. What it held can be billed again.'),
      $worklogs === 0 && !$fees => $this->t('This sheet holds no worklogs and no fees, so it cannot be billed.'),
      $worklogs === 0 && $state === 'draft' => $this->t('Billing locks the fees of this sheet. Voiding frees them again.'),
      $worklogs === 0 => $this->t('Voiding frees the fees of this sheet.'),
      $state === 'draft' && !$fees && $read['billing_type'] === 'fixed_fee' => $this->formatPlural($worklogs, 'This fixed-fee sheet needs a fee before it can be billed. Voiding frees its 1 worklog again.', 'This fixed-fee sheet needs a fee before it can be billed. Voiding frees its @count worklogs again.'),
      $state === 'draft' => $this->formatPlural($worklogs, 'Billing locks the 1 worklog of this sheet. Voiding frees it again.', 'Billing locks the @count worklogs of this sheet. Voiding frees them again.'),
      default => $this->formatPlural($worklogs, 'Voiding frees the 1 worklog of this sheet.', 'Voiding frees the @count worklogs of this sheet.'),
    };
  }

  /**
   * Hours, People, Tickets and Amount.
   *
   * @param array<string, mixed> $read
   *   The sheet's read().
   * @param int $worklogs
   *   The number of its worklogs.
   *
   * @return list<array<string, mixed>>
   *   The figures.
   */
  private function figures(array $read, int $worklogs): array {
    $totals = $read['totals'];
    $hours = BillingSheetFormat::hours($totals['seconds']);
    $loose = array_sum(array_column(array_filter($read['tickets'], static fn(array $ticket): bool => $ticket['identifier'] === NULL), 'seconds'));
    $amount = match (TRUE) {
      $read['fees'] !== [] => BillingSheetFormat::fees($read['fees']),
      $totals['rate'] !== NULL => $hours . ' × ' . BillingSheetFormat::money($totals['rate']),
      $read['billing_type'] === 'time_material' => (string) $this->t('The account has no hourly rate'),
      $read['billing_type'] === 'fixed_fee' && $totals['amount'] === NULL => (string) $this->t('No fee on this sheet'),
      default => '',
    };
    return [
      BillingSheetFormat::figure((string) $this->t('Hours'), $hours, (string) $this->formatPlural($worklogs, '1 worklog', '@count worklogs'), 'bb_track_worklog.duration_seconds'),
      BillingSheetFormat::figure((string) $this->t('People'), (string) $totals['people'], implode(', ', array_column($read['persons'], 'name')), 'bb_track_worklog.owner_user_id'),
      BillingSheetFormat::figure((string) $this->t('Tickets'), (string) $totals['tickets'], $loose === 0 ? '' : (string) $this->t('and @hours without ticket', ['@hours' => BillingSheetFormat::hours($loose)]), 'bb_track_worklog.ticket_id'),
      BillingSheetFormat::figure((string) $this->t('Amount'), BillingSheetFormat::money($totals['amount']), $amount, 'bb_track_billing_sheet'),
    ];
  }

  /**
   * The time by ticket, the fees and the total.
   *
   * @param array<string, mixed> $read
   *   The sheet's read().
   *
   * @return array<string, mixed>
   *   The component render array.
   */
  private function table(array $read): array {
    $people = [];
    foreach ($read['persons'] as $person) {
      foreach ($person['rows'] as $row) {
        $people[(string) $row['ticket']][$person['uid']] = $this->personInitials((string) $person['name']);
      }
    }
    $tickets = $read['tickets'];
    // Time without a ticket comes last.
    usort($tickets, static fn(array $left, array $right): int => ($left['identifier'] === NULL) <=> ($right['identifier'] === NULL)
      ?: strnatcmp((string) $left['identifier'], (string) $right['identifier']));
    // The time of a sheet with fees has no price of its own.
    $amounts = self::shares(array_column($tickets, 'seconds'), $read['billing_type'] === 'time_material' ? $read['totals']['amount'] : NULL);
    $rows = [];
    foreach ($tickets as $delta => $ticket) {
      $rows[] = [
        'cells' => [
          'ticket' => $ticket['identifier'] === NULL ? ['emphasis' => 'faint'] + self::text((string) $this->t('No ticket')) : [
            'kind' => 'stack',
            'lines' => [[['kind' => 'mono', 'value' => $ticket['identifier']], self::text((string) $ticket['title'])]],
          ],
          'people' => self::text(implode(', ', $people[(string) $ticket['identifier']] ?? [])),
          'hours' => self::text(BillingSheetFormat::hours($ticket['seconds'])),
          'amount' => self::text(BillingSheetFormat::money($amounts[$delta])),
        ],
      ];
    }
    foreach ($read['fees'] as $fee) {
      $rows[] = [
        'cells' => [
          'ticket' => self::text(BillingSheetFormat::fees([$fee])),
          'amount' => self::text(BillingSheetFormat::money($fee['amount'])),
        ],
      ];
    }
    $rows[] = [
      'total' => TRUE,
      'cells' => [
        'ticket' => ['emphasis' => 'strong'] + self::text((string) $this->t('Total')),
        'people' => self::text((string) $this->formatPlural($read['totals']['people'], '1 person', '@count people')),
        'hours' => self::text(BillingSheetFormat::hours($read['totals']['seconds'])),
        'amount' => self::text(BillingSheetFormat::money($read['totals']['amount'])),
      ],
    ];
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:table',
      '#props' => [
        'variant' => 'report',
        'columns' => [
          ['key' => 'ticket', 'label' => (string) $this->t('Ticket')],
          ['key' => 'people', 'label' => (string) $this->t('People')],
          ['key' => 'hours', 'label' => (string) $this->t('Hours'), 'num' => TRUE],
          ['key' => 'amount', 'label' => (string) $this->t('Amount'), 'num' => TRUE],
        ],
        'rows' => $rows,
      ],
    ];
  }

  /**
   * The amount split by seconds, so the shares add up to it to the cent.
   *
   * @param list<int> $seconds
   *   The seconds of each row.
   * @param int|null $amount
   *   The amount in cents, NULL when it is unknown.
   *
   * @return list<int|null>
   *   The cents of each row.
   */
  private static function shares(array $seconds, ?int $amount): array {
    $total = array_sum($seconds);
    $sum = $given = 0;
    $shares = [];
    foreach ($seconds as $part) {
      $sum += $part;
      $next = $total === 0 ? 0 : (int) round($amount * $sum / $total);
      $shares[] = $amount === NULL ? NULL : $next - $given;
      $given = $next;
    }
    return $shares;
  }

  /**
   * A text cell.
   *
   * @return array<string, string>
   *   The cell.
   */
  private static function text(string $value): array {
    return ['kind' => 'text', 'value' => $value];
  }

  /**
   * A zone around some content.
   *
   * @param array<mixed> $content
   *   The content.
   * @param array<string, mixed> $props
   *   The zone's props.
   * @param string $heading
   *   The heading, if any.
   *
   * @return array<string, mixed>
   *   The component render array.
   */
  private function zone(array $content, array $props, string $heading = ''): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:zone',
      '#props' => $props,
      '#slots' => ['content' => $content] + ($heading === '' ? [] : ['heading' => ['#plain_text' => $heading]]),
    ];
  }

}
