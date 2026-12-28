<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Core\Access\AccessResultReasonInterface;
use Drupal\Core\Routing\RouteMatch;
use Drupal\Tests\bb_core\Kernel\Statistics\InsightsFixtureTrait;
use Drupal\bb_core\Access\BbWorkspaceAccessCheck;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_track\Controller\BudgetsController;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * The Insights › Budgets page: who gets it and what surrounds its table.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class BudgetsPageTest extends WorkTimeTestBase {

  use BillingSheetFixtureTrait;
  use InsightsFixtureTrait;

  private const ROUTE = 'bb_track.workspace.insights_budgets';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['bb_conductor', 'bb_comment', 'bb_thread', 'bb_run', 'bb_term', 'bb_milestone'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user']);
    $this->container->get('router.builder')->rebuild();
    $this->installInsightsFigures();
  }

  /**
   * Leads open the page; others get 403, a lead of elsewhere 404.
   */
  public function testOnlyLeadsOfTheWorkspaceGetThePage(): void {
    self::assertTrue($this->access($this->employee)->isAllowed());
    foreach (['contributor', 'member', 'guest'] as $rank) {
      $user = $this->createUser([], 'week-' . $rank);
      $this->addMembership($this->fixtureWorkspace(), $user, [$rank]);
      $result = $this->access($user);
      self::assertFalse($result->isAllowed(), "A $rank is refused.");
      self::assertFalse($this->isMismatch($result), "A $rank gets 403, not 404.");
    }
    $south = $this->container->get('entity_type.manager')->getStorage('bb_workspace')
      ->create(['name' => 'South', 'slug' => 'south']);
    $south->save();
    assert($south instanceof BbWorkspaceInterface);
    $lead = $this->createUser([], 'south-lead');
    $this->addMembership($south, $lead, ['lead']);
    self::assertTrue($this->isMismatch($this->access($lead)));
  }

  /**
   * The table groups by customer; its link opens the create dialog.
   */
  public function testRowOffersItsSheet(): void {
    $this->account()->set('hourly_rate', '80.00')->save();
    $this->worklog('2026-08-03');
    $build = $this->page([]);
    $rows = $this->components($build, 'bb_theme:table')[0]['#props']['rows'];
    self::assertSame('Customer', $rows[0]['group']);
    $link = $rows[1]['cells']['ready']['lines'][1][0];
    self::assertSame('Create sheet for Project work', $link['aria_label']);
    self::assertSame('/week/billing-accounts/' . $this->account()->uuid() . '/create-sheet', $link['url']);
    self::assertStringContainsString('_wrapper_format=island_dialog', $link['hx']['get']);
    self::assertSame('€80', $rows[2]['cells']['ready']['value']);
    self::assertContains('1 of 1 accounts', array_column(array_column($this->components($build, 'bb_theme:text'), '#props'), 'text'));
  }

  /**
   * State, filters and the way back from them stay in the address.
   */
  public function testStateAndFiltersKeepEachOther(): void {
    $build = $this->page(['filter' => ['type' => ['time_material']], 'junk' => 'x']);
    $switch = $this->components($build, 'bb_theme:segmented_control')[0]['#props']['items'];
    self::assertSame(['Active' => TRUE, 'Archived' => FALSE], array_column($switch, 'active', 'label'));
    self::assertSame('/week/insights/budgets?filter%5Btype%5D%5B0%5D=time_material&state=archived', $switch[1]['url']);
    $pickers = array_column(array_column($this->components($build, 'bb_theme:option_picker'), '#props'), 'value_label', 'label');
    self::assertSame([
      'Group' => 'All',
      'Project' => 'All',
      'Type' => 'Time & materials',
      'Budget status' => 'All',
    ], $pickers);

    $build = $this->page(['state' => 'archived', 'filter' => ['type' => ['time_material']]]);
    $clear = array_values(array_filter($this->components($build, 'bb_theme:button'), static fn (array $button): bool => $button['#props']['label'] === 'Clear filters'));
    self::assertSame('/week/insights/budgets?state=archived', $clear[0]['#props']['href']);
  }

  /**
   * Without a match the page explains itself and shows no empty table.
   */
  public function testEmptyStateIsExplained(): void {
    $build = $this->page(['state' => 'archived']);
    self::assertSame([], $this->components($build, 'bb_theme:table'));
    self::assertSame('No archived billing accounts.', $this->components($build, 'bb_theme:empty-state')[0]['#props']['message']);
    $build = $this->page(['filter' => ['status' => ['over']]]);
    self::assertSame('No active billing account matches these filters. Clear them to see all.', $this->components($build, 'bb_theme:empty-state')[0]['#props']['message']);
    self::assertContains('0 of 1 accounts', array_column(array_column($this->components($build, 'bb_theme:text'), '#props'), 'text'));
  }

  /**
   * Renders the fixture workspace's page as its lead.
   *
   * @param array<string, mixed> $query
   *   The request query.
   *
   * @return array<string, mixed>
   *   The page render array.
   */
  private function page(array $query): array {
    $this->setCurrentUser($this->employee);
    $route = $this->container->get('router.route_provider')->getRouteByName(self::ROUTE);
    $request = Request::create('/week/insights/budgets', 'GET', $query);
    $request->setSession($this->container->get('request_stack')->getCurrentRequest()->getSession());
    $this->container->get('request_stack')->push($request);
    $match = new RouteMatch(self::ROUTE, $route, ['bb_workspace' => $this->fixtureWorkspace()], ['bb_workspace' => 'week']);
    return BudgetsController::create($this->container)->page($match, $request);
  }

  /**
   * Every component render array of one id, depth first.
   *
   * @param array<mixed> $build
   *   A render array.
   * @param string $id
   *   The component id.
   *
   * @return list<array<string, mixed>>
   *   The matching render arrays.
   */
  private function components(array $build, string $id): array {
    $found = ($build['#component'] ?? NULL) === $id ? [$build] : [];
    foreach (array_filter($build, 'is_array') as $value) {
      array_push($found, ...$this->components($value, $id));
    }
    return $found;
  }

  /**
   * The access result for the fixture workspace's page.
   */
  private function access(mixed $account): mixed {
    return $this->container->get('access_manager')->checkNamedRoute(self::ROUTE, ['bb_workspace' => 'week'], $account, TRUE);
  }

  /**
   * Whether the result means another workspace, answered as 404.
   */
  private function isMismatch(mixed $result): bool {
    return $result instanceof AccessResultReasonInterface && $result->getReason() === BbWorkspaceAccessCheck::WORKSPACE_MISMATCH_REASON;
  }

}
