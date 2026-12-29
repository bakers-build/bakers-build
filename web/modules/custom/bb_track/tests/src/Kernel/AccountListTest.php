<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Url;
use Drupal\bb_track\Controller\AccountListController;
use Drupal\bb_track\Controller\AccountPageController;
use Drupal\bb_track\Entity\Account;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The accounts on the project's Billing tab.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class AccountListTest extends WorkTimeTestBase {

  use BillingSheetFixtureTrait;
  use FeeFixtureTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installFees();
    $clock = $this->createStub(TimeInterface::class);
    $clock->method('getRequestTime')->willReturn(strtotime('2026-09-15 12:00:00 UTC'));
    $clock->method('getCurrentTime')->willReturn(strtotime('2026-09-15 12:00:00 UTC'));
    $this->container->set('datetime.time', $clock);
    // Built with the real clock when setUp saved the account.
    $this->container->set('bb_track.account_fees', NULL);
  }

  /**
   * One row per type, the default first, then by name.
   */
  public function testRowPerType(): void {
    $this->change(['name' => 'Work', 'hourly_rate' => '110', 'budget_kind' => 'amount', 'budget_value' => '1000']);
    $this->worklog('2026-08-03', ['seconds' => 7200, 'ticket_id' => $this->ticketId()]);
    $monthly = $this->add('Care', [
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'monthly',
      'fixed_fee' => '4500',
      'hourly_rate' => '100',
      'month_first' => '2026-08',
      'month_last' => '2027-07',
    ]);
    $this->worklog('2026-08-03', ['seconds' => 36000, 'account_id' => $monthly->id()]);
    $this->worklog('2026-09-01', ['seconds' => 5400, 'account_id' => $monthly->id()]);
    $internal = $this->add('Alignment', [
      'billing_type' => 'non_billable',
      'budget_kind' => 'hours',
      'budget_value' => '40',
    ]);
    $this->worklog('2026-08-03', ['seconds' => 113400, 'account_id' => $internal->id()]);
    $this->add('Audit', ['billing_type' => 'fixed_fee', 'fixed_fee' => '8000', 'hourly_rate' => '110']);
    $search = $this->add('Search', []);
    $fees = $this->container->get('bb_track.account_fees');
    $backend = $this->milestone('Backend');
    $fees->saveFees($search, ['billing_type' => 'fixed_fee', 'fee_kind' => 'milestones', 'hourly_rate' => '110'], [
      ['milestone' => $backend, 'fee' => '900'],
      ['milestone' => $this->milestone('Go-live'), 'fee' => '100'],
    ]);
    $fees->release($search, 'milestone:' . $backend->uuid());

    self::assertSame([
      [
        'Work / Since 3 Aug 2026 · 1 ticket',
        'Time & materials',
        '€110 / h',
        '€220 / 2.0 h',
        '€780 / 78% left',
        'Default',
      ],
      ['Alignment / Never billed · 0 tickets', 'Non-billable', '40 h', '31.5 h', '8.5 h / 21% left'],
      ['Audit / Not released · 0 tickets', 'Fixed fee · Single', '€8,000', '€0 / 0.0 h', '€8,000 / 100% left'],
      [
        'Care / Aug 2026 – Jul 2027 · 0 tickets',
        'Fixed fee · Monthly',
        '€4,500 / month',
        '€150 / 1.5 h this month',
        '€4,350 / 97% left this month',
      ],
      [
        'Search / 2 milestones, 1 released · 0 tickets',
        'Fixed fee · Milestones',
        '€1,000',
        '€0 / 0.0 h',
        '€1,000 / 100% left',
      ],
    ], $this->rows());
    self::assertStringNotContainsString('critical', (string) json_encode($this->page()));

    $table = $this->components($this->page(), 'bb_theme:table')[0]['#props'];
    self::assertTrue($table['row_links']);
    $link = $table['rows'][1]['cells']['account']['lines'][0][0];
    self::assertSame(['link', 'Alignment', $this->url($internal)], [$link['kind'], $link['value'], $link['url']]);
  }

  /**
   * What nobody knows reads "—", never 0.
   */
  public function testUnknownValues(): void {
    $this->worklog('2026-08-03');
    self::assertSame(
      ['Project work / Since 3 Aug 2026 · 0 tickets', 'Time & materials', '—', '— / 1.0 h', '—', 'Default'],
      $this->rows()[0],
    );
    $this->change(['budget_kind' => 'amount', 'budget_value' => '1000']);
    self::assertSame('—', $this->rows()[0][4]);
    // An hours budget needs no rate.
    $this->change(['budget_kind' => 'hours', 'budget_value' => '10', 'budget_resets_monthly' => TRUE]);
    self::assertSame(['— / 0.0 h this month', '10 h / 100% left this month'], array_slice($this->rows()[0], 3, 2));

    $this->change(['billing_type' => 'fixed_fee', 'fee_kind' => 'milestones', 'hourly_rate' => '100']);
    self::assertSame(
      ['Project work / No milestones yet · 0 tickets', 'Fixed fee · Milestones', '—', '€100 / 1.0 h', '—'],
      array_slice($this->rows()[0], 0, 5),
    );
    // Its months start later, so this month has no fee.
    $this->change([
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'monthly',
      'fixed_fee' => '150',
      'month_first' => '2026-10',
    ]);
    self::assertSame(
      ['Project work / Since Oct 2026 · 0 tickets', 'Fixed fee · Monthly', '€150 / month', '—', '—'],
      array_slice($this->rows()[0], 0, 5),
    );
  }

  /**
   * An exceeded budget is red and says "over", as on the account's page.
   */
  public function testExceededBudget(): void {
    $this->change(['hourly_rate' => '110', 'budget_kind' => 'amount', 'budget_value' => '100']);
    $this->worklog('2026-08-03');
    $cells = $this->components($this->page(), 'bb_theme:table')[0]['#props']['rows'][0]['cells'];
    self::assertSame(['−€10 / 10% over', '€110 / 1.0 h'], [$this->cell($cells['left']), $this->cell($cells['recorded'])]);
    self::assertSame(['critical', 'critical'], array_column(array_merge(...$cells['left']['lines']), 'emphasis'));
    unset($cells['left']);
    self::assertStringNotContainsString('critical', (string) json_encode($cells));

    $tiles = $this->components(AccountPageController::create($this->container)->page($this->project, $this->account()), 'bb_theme:stat-tile');
    self::assertSame(['€110', '−€10', '10% over'], [
      $tiles[1]['#props']['value'],
      $tiles[2]['#props']['value'],
      $tiles[2]['#props']['detail'],
    ]);
  }

  /**
   * Archived accounts stay below, linked; without an active one a text says so.
   */
  public function testArchivedAccountsAndEmptyList(): void {
    self::assertSame([], $this->components($this->page(), 'bb_theme:collapsible'));
    $pilot = $this->add('Pilot <b>', ['billing_type' => 'fixed_fee', 'fixed_fee' => '500']);
    $pilot->set('active', FALSE)->save();
    $page = $this->page();
    self::assertCount(1, $this->rows());
    $archived = $this->components($page, 'bb_theme:collapsible')[0];
    self::assertSame('Archived accounts (1)', $archived['#slots']['label']['#plain_text']);
    $cells = $this->components($archived, 'bb_theme:list')[0]['#props']['items'][0]['cells'];
    self::assertSame(
      ['link', 'Pilot <b>', $this->url($pilot)],
      [$cells['name']['kind'], $cells['name']['value'], $cells['name']['url']],
    );
    self::assertSame(['Fixed fee · Single', 'Archived'], [$cells['type']['value'], $cells['state']['label']]);

    $this->account()->set('is_default', FALSE)->set('active', FALSE)->save();
    $page = $this->page();
    self::assertSame([], $this->components($page, 'bb_theme:table'));
    self::assertSame(
      'This project has no active billing account. Create one to start booking time against it.',
      $this->components($page, 'bb_theme:text')[0]['#props']['text'],
    );
  }

  /**
   * Gives the fixture account exactly these terms.
   *
   * @param array<string, mixed> $values
   *   The terms, and a name.
   */
  private function change(array $values): void {
    $this->container->get('bb_track.assignments')->saveAccount(
      (int) $this->project->id(),
      $values + ['name' => 'Project work', 'billing_type' => 'time_material'],
      $this->accountId,
    );
  }

  /**
   * Adds an account to the project.
   *
   * @param string $name
   *   Its name.
   * @param array<string, mixed> $terms
   *   Its terms.
   */
  private function add(string $name, array $terms): Account {
    return $this->container->get('bb_track.assignments')->saveAccount((int) $this->project->id(), ['name' => $name] + $terms);
  }

  /**
   * The id of a new ticket of the project.
   */
  private function ticketId(): int {
    $ticket = $this->container->get('entity_type.manager')->getStorage('bb_ticket')->create([
      'title' => 'Ticket',
      'project_id' => $this->project->id(),
      'workflow' => 'bb_work',
    ]);
    $ticket->save();
    return (int) $ticket->id();
  }

  /**
   * The address of an account's page.
   */
  private function url(Account $account): string {
    return Url::fromRoute('bb_track.account_page', [
      'bb_project' => $this->project->uuid(),
      'bb_track_account' => $account->id(),
    ])->toString();
  }

  /**
   * The Billing tab.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function page(): array {
    return AccountListController::create($this->container)->page($this->project);
  }

  /**
   * The cells of the table as text.
   *
   * @return list<list<string>>
   *   The rows.
   */
  private function rows(): array {
    $rows = $this->components($this->page(), 'bb_theme:table')[0]['#props']['rows'];
    return array_map(fn (array $row): array => array_values(array_map($this->cell(...), $row['cells'])), array_values($rows));
  }

  /**
   * A cell as text; a stack joins its lines.
   */
  private function cell(array $cell): string {
    return $cell['kind'] === 'stack'
      ? implode(' / ', array_map(fn (array $line): string => $this->cell($line[0]), $cell['lines']))
      : (string) ($cell['value'] ?? $cell['label']);
  }

  /**
   * Every component render array of one id, depth first.
   *
   * @return list<array<string, mixed>>
   *   The matching render arrays.
   */
  private function components(array $build, string $id): array {
    $found = ($build['#component'] ?? NULL) === $id ? [$build] : [];
    foreach ($build as $value) {
      if (is_array($value)) {
        array_push($found, ...$this->components($value, $id));
      }
    }
    return $found;
  }

}
