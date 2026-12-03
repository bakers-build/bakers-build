<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Related-record lists are views placed in their entity view display.
 *
 * Each place names a `views_block` in the display, in both config homes, and
 * the view's display renders its rows with `bb_rows` in an entity view mode,
 * so Designbook can mirror the list as a view.
 */
#[Group('bb_core')]
final class ViewPlacementConfigTest extends UnitTestCase {

  /**
   * The config homes that must agree.
   */
  private const HOMES = ['config/sync', 'recipes/bakers/config'];

  /**
   * Places: display, view, view display, row entity type, row view mode.
   *
   * @return array<string, array{string, string, string, string, string}>
   *   One place per case.
   */
  public static function places(): array {
    return [
      'ticket run history' => ['bb_ticket.bb_ticket.full', 'ticket_runs', 'ticket_runs', 'bb_run', 'teaser'],
      'ticket handoffs' => ['bb_ticket.bb_ticket.full', 'ticket_comments', 'handoffs', 'bb_comment', 'teaser'],
      'ticket latest summary' => [
        'bb_ticket.bb_ticket.full', 'ticket_comments', 'latest_summary', 'bb_comment', 'teaser',
      ],
      'ticket reviews' => ['bb_ticket.bb_ticket.full', 'ticket_comments', 'reviews', 'bb_comment', 'review_entry'],
      'ticket sub-tickets' => [
        'bb_ticket.bb_ticket.full', 'ticket_relations', 'sub_tickets', 'bb_ticket', 'list_item_compact',
      ],
      'ticket deployments' => ['bb_ticket.bb_ticket.full', 'ticket_relations', 'deployments', 'bb_ticket', 'chip'],
      'run latest summary' => ['bb_run.bb_run.full', 'ticket_comments', 'run_latest_summary', 'bb_comment', 'teaser'],
      'comment previous' => [
        'bb_comment.bb_comment.full', 'ticket_comments', 'previous', 'bb_comment', 'context_previous',
      ],
      'comment next' => ['bb_comment.bb_comment.full', 'ticket_comments', 'next', 'bb_comment', 'context_next'],
      'review previous' => ['bb_comment.review.full', 'ticket_comments', 'previous', 'bb_comment', 'context_previous'],
      'review next' => ['bb_comment.review.full', 'ticket_comments', 'next', 'bb_comment', 'context_next'],
      'conductor activities' => ['bb_conductor.bb_conductor.full', 'activities', 'conductor', 'bb_activity', 'full'],
      'machine activities' => ['bb_machine.bb_machine.full', 'activities', 'machine', 'bb_activity', 'full'],
      'project activities' => ['bb_project.bb_project.full', 'activities', 'project', 'bb_activity', 'compact'],
      'team activities' => ['bb_team.bb_team.full', 'activities', 'team', 'bb_activity', 'full'],
      'group activities' => ['bb_group.bb_group.full', 'activities', 'group', 'bb_activity', 'full'],
      'run activity' => ['bb_run.bb_run.full', 'activities', 'run_latest', 'bb_activity', 'full'],
      'project needs attention' => [
        'bb_project.bb_project.full', 'project_overview', 'attention', 'bb_ticket', 'attention_item',
      ],
      'project epics' => ['bb_project.bb_project.full', 'project_overview', 'epics', 'bb_ticket', 'epic_progress'],
      'project epics tab' => ['bb_project.bb_project.epics', 'project_overview', 'epics', 'bb_ticket', 'epic_progress'],
      'project shipments' => [
        'bb_project.bb_project.full', 'project_overview', 'shipments', 'bb_ticket', 'shipment_item',
      ],
    ];
  }

  /**
   * The display places the view block, which lists rows in a view mode.
   */
  #[DataProvider('places')]
  public function testThePlaceIsViewBlockWithEntityRows(string $display, string $view, string $view_display, string $entity_type, string $view_mode): void {
    foreach (self::HOMES as $home) {
      $placement = $this->read($home, "core.entity_view_display.$display");
      self::assertStringContainsString("'views_block:$view-$view_display'", $placement, "$home: $display places $view:$view_display.");

      $config = Yaml::decode($this->read($home, "views.view.$view"));
      $displays = $config['display'];
      self::assertArrayHasKey($view_display, $displays, "$home: $view has $view_display.");
      self::assertSame('block', $displays[$view_display]['display_plugin']);
      $options = $displays[$view_display]['display_options'] + $displays['default']['display_options'];
      self::assertSame('bb_rows', $options['style']['type'], "$home: $view:$view_display uses bb_rows.");
      self::assertSame("entity:$entity_type", $options['row']['type']);
      self::assertSame($view_mode, $options['row']['options']['view_mode']);
      self::assertSame('tag', $options['cache']['type'], "$home: $view:$view_display caches by tag.");
    }
  }

  /**
   * The latest summary is a view with a limit of one.
   */
  public function testTheLatestSummaryIsLimitedToOne(): void {
    foreach (self::HOMES as $home) {
      $displays = Yaml::decode($this->read($home, 'views.view.ticket_comments'))['display'];
      foreach (['latest_summary', 'run_latest_summary'] as $id) {
        self::assertSame('some', $displays[$id]['display_options']['pager']['type']);
        self::assertSame(1, $displays[$id]['display_options']['pager']['options']['items_per_page'], "$home: $id");
      }
      // A run shows its newest activity; a detail feed the newest 20.
      $displays = Yaml::decode($this->read($home, 'views.view.activities'))['display'];
      self::assertSame(1, $displays['run_latest']['display_options']['pager']['options']['items_per_page'], "$home: run_latest");
      self::assertSame(20, $displays['default']['display_options']['pager']['options']['items_per_page'], "$home: feeds");
      // Needs attention shows the first five unhealthy tickets.
      $displays = Yaml::decode($this->read($home, 'views.view.project_overview'))['display'];
      self::assertSame(5, $displays['attention']['display_options']['pager']['options']['items_per_page'], "$home: attention");
    }
  }

  /**
   * Reads one config file from a home.
   */
  private function read(string $home, string $name): string {
    $path = dirname(__DIR__, 7) . "/$home/$name.yml";
    self::assertFileExists($path);
    return (string) file_get_contents($path);
  }

}
