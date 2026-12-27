<?php

declare(strict_types=1);

namespace Drupal\bb_track\Controller;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Template\Attribute;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Form\OverlayTrigger;
use Drupal\bb_core\Render\EntityFormSurface;
use Drupal\bb_track\BillingSheets;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Form\WorklogFormLayout;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The billing sheet lists of a workspace and a project, and the detail page.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final class BillingSheetController implements ContainerInjectionInterface {

  use StringTranslationTrait;

  private const PAGE_SIZE = 50;

  private const TONES = ['draft' => 'attention', 'billed' => 'running', 'voided' => 'offline'];

  /**
   * Constructs the controller.
   */
  public function __construct(
    private readonly BillingSheets $sheets,
    private readonly DateFormatterInterface $dates,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('bb_track.billing_sheets'),
      $container->get('date.formatter'),
      $container->get('current_user'),
    );
  }

  /**
   * The sheets of the whole workspace.
   *
   * @return array<string, mixed>
   *   The page render array.
   */
  public function workspaceList(RouteMatchInterface $route_match, Request $request): array {
    return $this->listPage($this->workspace($route_match), NULL, $request);
  }

  /**
   * The sheets of the accounts of one project.
   *
   * @return array<string, mixed>
   *   The page render array.
   */
  public function projectList(RouteMatchInterface $route_match, Request $request): array {
    $workspace = $this->workspace($route_match);
    $project = $route_match->getParameter('bb_project');
    $group = $project instanceof ContentEntityInterface ? $project->get('group_id')->entity : NULL;
    if (!$group instanceof ContentEntityInterface || (int) $group->get('workspace_id')->target_id !== (int) $workspace->id()) {
      throw new NotFoundHttpException('No such project in this workspace.');
    }
    return $this->listPage($workspace, (int) $project->id(), $request);
  }

  /**
   * One sheet: header, totals, budget, people, tickets and its actions.
   *
   * @return array<string, mixed>
   *   The page render array.
   */
  public function detail(RouteMatchInterface $route_match, Request $request): array {
    $workspace = $this->workspace($route_match);
    $sheet = $route_match->getParameter('bb_track_billing_sheet');
    if (!$sheet instanceof BillingSheet || (int) $sheet->get('workspace_id')->target_id !== (int) $workspace->id()) {
      throw new NotFoundHttpException('No such billing sheet in this workspace.');
    }
    $read = $this->sheets->read($sheet);
    $content = [
      'header' => [
        '#type' => 'component',
        '#component' => 'bb_theme:page_header',
        '#props' => [
          'title' => $read['number'],
          'description' => $read['account']['name'] . ' · ' . $this->period($read),
        ],
        '#slots' => ['actions' => $this->actions($sheet, $read['state'], $request)],
      ],
      'details' => $this->zone($this->t('Details'), $this->table(['label' => '', 'value' => ''], $this->detailRows($read))),
      'totals' => $this->zone($this->t('Totals'), $this->table(['label' => '', 'value' => ''], $this->totalRows($read))),
    ];
    if ($read['fees'] !== []) {
      $content['fees'] = $this->zone($this->t('Fees'), $this->table(
        ['fee' => $this->t('Fee'), 'amount' => $this->t('Amount')],
        array_map(fn(array $fee): array => [
          'fee' => $this->text($fee['label']),
          'amount' => $this->text($this->money($fee['amount'])),
        ], $read['fees']),
        ['amount'],
      ));
    }
    foreach ($read['persons'] as $person) {
      $heading = $person['name'] . ' · ' . $this->hours($person['seconds']) . ($person['amount'] === NULL ? '' : ' · ' . $this->money($person['amount']));
      $content['person_' . $person['uid']] = $this->zone($heading, $this->table(
        [
          'date' => $this->t('Date'),
          'ticket' => $this->t('Ticket'),
          'description' => $this->t('Description'),
          'hours' => $this->t('Hours'),
        ],
        array_map(fn(array $row): array => [
          'date' => $this->text($row['date']),
          'ticket' => $this->text(trim(($row['ticket'] ?? '') . ' ' . ($row['ticket_title'] ?? ''))),
          'description' => $this->text($row['description'] ?? ''),
          'hours' => $this->text($this->hours($row['seconds'])),
        ], $person['rows']),
      ));
    }
    $content['tickets'] = $this->zone($this->t('Tickets'), $this->table(
      ['ticket' => $this->t('Ticket'), 'hours' => $this->t('Hours')],
      array_map(fn(array $ticket): array => [
        'ticket' => $this->text($ticket['identifier'] === NULL ? (string) $this->t('No ticket') : trim($ticket['identifier'] . ' ' . ($ticket['title'] ?? ''))),
        'hours' => $this->text($this->hours($ticket['seconds'])),
      ], $read['tickets']),
    ));
    $content['#title'] = $read['number'];
    $content['#cache'] = ['max-age' => 0];
    return EntityFormSurface::wrap($content);
  }

  /**
   * The list table with its Previous and Next buttons.
   *
   * @return array<string, mixed>
   *   The page render array.
   */
  private function listPage(BbWorkspaceInterface $workspace, ?int $project, Request $request): array {
    $page = max(0, $request->query->getInt('page'));
    $filters = ['workspace' => (int) $workspace->id()] + ($project === NULL ? [] : ['project' => $project]);
    $result = $this->sheets->list($filters, self::PAGE_SIZE, $page * self::PAGE_SIZE);
    $rows = [];
    foreach ($result['rows'] as $row) {
      $rows[] = [
        'number' => [
          'kind' => 'link',
          'value' => $row['number'],
          'url' => Url::fromRoute('entity.bb_track_billing_sheet.canonical', [
            'bb_workspace' => $workspace->get('slug')->value,
            'bb_track_billing_sheet' => $row['uuid'],
          ])->toString(),
        ],
        'state' => $this->badge($row['state']),
        'account' => $this->text($row['account']['name']),
        'period' => $this->text($this->period($row)),
        'hours' => $this->text($this->hours($row['seconds'])),
        'amount' => $this->text($row['amount'] === NULL ? '—' : $this->money($row['amount'])),
        'reference' => ['kind' => 'mono', 'value' => (string) $row['external_reference']],
      ];
    }
    $buttons = [];
    foreach ([[$this->t('Previous'), $page - 1], [$this->t('Next'), $page + 1]] as [$label, $target]) {
      if ($target >= 0 && $target * self::PAGE_SIZE < $result['total']) {
        $buttons[] = [
          '#type' => 'component',
          '#component' => 'bb_theme:button',
          '#props' => [
            'label' => (string) $label,
            'href' => Url::fromRoute('<current>', [], ['query' => ['page' => $target]])->toString(),
            'variant' => 'ghost',
          ],
        ];
      }
    }
    $columns = [
      'number' => $this->t('Number'),
      'state' => $this->t('State'),
      'account' => $this->t('Account'),
      'period' => $this->t('Period'),
      'hours' => $this->t('Hours'),
      'amount' => $this->t('Amount'),
      'reference' => $this->t('Reference'),
    ];
    $build = [
      'sheets' => $this->zone($this->t('Billing sheets'), $this->table($columns, $rows, ['hours', 'amount'])),
      'pager' => $buttons,
      '#cache' => ['max-age' => 0],
    ];
    return EntityFormSurface::wrap($build);
  }

  /**
   * The route's workspace.
   */
  private function workspace(RouteMatchInterface $route_match): BbWorkspaceInterface {
    $workspace = $route_match->getParameter('bb_workspace');
    if (!$workspace instanceof BbWorkspaceInterface) {
      throw new NotFoundHttpException('No workspace in the current route.');
    }
    return $workspace;
  }

  /**
   * The Bill and Void buttons the sheet's state and the viewer allow.
   *
   * @return array<string, mixed>
   *   The buttons; each opens its confirm dialog.
   */
  private function actions(BillingSheet $sheet, string $state, Request $request): array {
    $workspace = $sheet->get('workspace_id')->entity;
    if ($state === 'voided' || !$workspace instanceof BbWorkspaceInterface || !$this->sheets->mayManage($this->currentUser, $workspace)) {
      return [];
    }
    $buttons = [];
    $offered = [
      'bill' => [$this->t('Bill'), 'draft', 'primary'],
      'void' => [$this->t('Void'), NULL, 'danger'],
    ];
    foreach ($offered as $action => [$label, $only, $variant]) {
      if ($only !== NULL && $state !== $only) {
        continue;
      }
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
   * Header rows of the detail page.
   *
   * @param array<string, mixed> $read
   *   The sheet's read().
   *
   * @return list<array<string, array<string, mixed>>>
   *   Table rows.
   */
  private function detailRows(array $read): array {
    $when = fn(?int $time, ?array $who): string => $time === NULL ? '—' : $this->dates->format($time, 'short') . ($who === NULL ? '' : ' · ' . $who['name']);
    $types = [
      'time_material' => $this->t('Time and material'),
      'fixed_fee' => $this->t('Fixed fee'),
      'non_billable' => $this->t('Non-billable'),
    ];
    $values = [
      [$this->t('State'), $this->badge($read['state'])],
      [$this->t('External reference'), $this->text((string) ($read['external_reference'] ?? '—'))],
      [$this->t('Account'), $this->text($read['account']['name'])],
      [$this->t('Account external ID'), $this->text((string) ($read['account']['external_id'] ?? '—'))],
      [$this->t('Project'), $this->text($read['project']['name'] ?? '—')],
      [$this->t('Billing type'), $this->text((string) $types[$read['billing_type']])],
      [$this->t('Period'), $this->text($this->period($read))],
      [$this->t('Note'), $this->text((string) ($read['note'] ?? '—'))],
      [$this->t('Created'), $this->text($when($read['created'], $read['created_by']))],
      [$this->t('Billed'), $this->text($when($read['billed'], $read['billed_by']))],
    ];
    return array_map(fn(array $pair): array => [
      'label' => $this->text((string) $pair[0]),
      'value' => $pair[1],
    ], $values);
  }

  /**
   * Totals and budget rows of the detail page.
   *
   * @param array<string, mixed> $read
   *   The sheet's read().
   *
   * @return list<array<string, array<string, mixed>>>
   *   Table rows.
   */
  private function totalRows(array $read): array {
    $totals = $read['totals'];
    $values = [
      [$this->t('Hours'), $this->hours($totals['seconds'])],
      [$this->t('People'), (string) $totals['people']],
      [$this->t('Tickets'), (string) $totals['tickets']],
    ];
    if ($totals['rate'] !== NULL) {
      $values[] = [$this->t('Rate per hour'), $this->money($totals['rate'])];
    }
    if ($totals['amount'] !== NULL) {
      $label = $totals['billing_type'] === 'fixed_fee' ? $this->t('Fixed fee') : $this->t('Amount');
      $values[] = [$label, $this->money($totals['amount'])];
    }
    if ($read['budget'] !== NULL) {
      $format = fn(int $value): string => $read['budget']['type'] === 'hours' ? $this->hours($value) : $this->money($value);
      $values[] = [$this->t('Budget'), $format($read['budget']['total'])];
      $values[] = [$this->t('Used before this sheet'), $format($read['budget']['before'])];
      $values[] = [$this->t('Used by this sheet'), $format($read['budget']['this'])];
      $values[] = [$this->t('Remaining'), $format($read['budget']['remaining'])];
    }
    return array_map(fn(array $pair): array => [
      'label' => $this->text((string) $pair[0]),
      'value' => $this->text($pair[1]),
    ], $values);
  }

  /**
   * A table component; an empty-label column set renders without a header.
   *
   * @param array<string, mixed> $columns
   *   Labels by column key.
   * @param array<array<string, mixed>> $rows
   *   Cells by column key.
   * @param list<string> $numeric
   *   Keys of right-aligned columns.
   *
   * @return array<string, mixed>
   *   The component render array.
   */
  private function table(array $columns, array $rows, array $numeric = []): array {
    $set = [];
    foreach ($columns as $key => $label) {
      $set[] = ['key' => $key, 'label' => (string) $label] + (in_array($key, $numeric, TRUE) ? ['num' => TRUE] : []);
    }
    $rows = array_map(static fn(array $cells): array => ['cells' => $cells], $rows);
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:table',
      '#props' => ['columns' => $set, 'rows' => $rows],
    ];
  }

  /**
   * A zone with a heading around some content.
   *
   * @param mixed $heading
   *   The heading text.
   * @param array<string, mixed> $content
   *   The content.
   *
   * @return array<string, mixed>
   *   The component render array.
   */
  private function zone(mixed $heading, array $content): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:zone',
      '#props' => ['inset' => 'lg', 'gap' => 'sm'],
      '#slots' => ['heading' => ['#plain_text' => (string) $heading], 'content' => $content],
    ];
  }

  /**
   * A text cell.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private function text(string $value): array {
    return ['kind' => 'text', 'value' => $value];
  }

  /**
   * A state badge cell.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private function badge(string $state): array {
    $label = match ($state) {
      'draft' => $this->t('Draft'),
      'billed' => $this->t('Billed'),
      'voided' => $this->t('Voided'),
      default => $state,
    };
    return ['kind' => 'badge', 'label' => $label, 'tone' => self::TONES[$state] ?? 'neutral'];
  }

  /**
   * Seconds as H:MM hours.
   */
  private function hours(int $seconds): string {
    return WorklogFormLayout::formatDuration($seconds) . ' h';
  }

  /**
   * Cents as EUR.
   */
  private function money(int $cents): string {
    // shortcut: EUR only, as BillingSheets; add a currency per account.
    return number_format($cents / 100, 2, '.', ',') . ' EUR';
  }

  /**
   * The period of a read() or list() row.
   *
   * @param array<string, mixed> $row
   *   A row with period_from and period_to.
   */
  private function period(array $row): string {
    return $row['period_from'] === $row['period_to'] ? $row['period_from'] : $row['period_from'] . ' – ' . $row['period_to'];
  }

}
