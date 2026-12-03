<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\user\UserInterface;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Yaml\Yaml;

/**
 * Views honour the read scope (V6).
 *
 * The traversing rules of bb_run and bb_comment are covered by
 * TicketRelatedViewsTest, whose ticket ids differ from the project ids.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class WorkspaceReadScopeViewsTest extends KernelTestBase {

  use WorkspaceReadScopeTestTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'filter', 'field', 'og', 'views', 'block',
    'ui_patterns', 'ui_patterns_views', 'ui_patterns_field_formatters',
    'better_exposed_filters', 'views_autocomplete_filters', 'display_builder',
    'display_builder_entity_view', 'display_builder_page_layout',
    'bb_core',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installReadScopeEnvironment();
    // ui_patterns builds a sample bb_ticket while resolving the View's row
    // plugin, and that sample references bb_term bundles; the recipe owns
    // them, and installReadScopeEnvironment() creates type/recipe/label.
    $this->buildTwoWorkspaceWorld();
  }

  /**
   * The ticket dashboard View returns the member's workspace and no other.
   */
  public function testActiveTicketsViewIsWorkspaceScoped(): void {
    $this->importFixtureView('active_tickets');
    $pm = $this->createScopedProjectManager();

    $ids = $this->executeViewAs('active_tickets', $pm);

    self::assertSame(
      [(int) $this->fixture('a', 'bb_ticket')->id()],
      $ids,
      "The single-level project_id condition maps correctly in Views, so the "
      . 'dashboard shows the account its own workspace only.',
    );
  }

  /**
   * The conductor dashboard View returns the member's workspace and no other.
   *
   * MIGRATED by BB-378 from `nodes` to `bb_conductors`, not weakened: the
   * former was deleted with `bb_theme:node-row`, the component it rendered,
   * which is reachable from no Designbook scene. Both Views sit on the same
   * base table (`bb_conductor`) and ship from the same `config/install`, and
   * ::executeViewAs() runs the query without the access plugin, so the OG scope
   * this asserts is exercised exactly as before.
   */
  public function testConductorViewIsWorkspaceScoped(): void {
    $this->importFixtureView('bb_conductors');
    $pm = $this->createScopedProjectManager();

    $ids = $this->executeViewAs('bb_conductors', $pm);

    self::assertContains((int) $this->fixture('a', 'bb_conductor')->id(), $ids);
    self::assertNotContains((int) $this->fixture('b', 'bb_conductor')->id(), $ids);
  }

  /**
   * Imports one View fixture through the config factory.
   *
   * Written as raw config rather than through the View entity API on purpose:
   * saving a View runs calculateDependencies(), which asks the ui_patterns row
   * plugin for a sample bb_ticket, and generating one emits dozens of
   * warnings from contrib state_machine while phpunit.xml sets failOnWarning.
   * Only the query is under test, and ::execute() reaches it without that pass.
   *
   * @param string $view_id
   *   The View's config id.
   */
  private function importFixtureView(string $view_id): void {
    $path = $this->root . '/'
      . $this->container->get('extension.list.module')->getPath('bb_core')
      . '/tests/fixtures/views/views.view.' . $view_id . '.yml';
    self::assertFileExists($path);
    $values = Yaml::parseFile($path);
    unset($values['_core']);
    $values['uuid'] = $this->container->get('uuid')->generate();
    $this->config('views.view.' . $view_id)->setData($values)->save();
  }

  /**
   * Creates a project-manager-shaped account scoped to workspace A.
   *
   * @return \Drupal\user\UserInterface
   *   The account.
   */
  private function createScopedProjectManager(): UserInterface {
    $account = $this->createAccount('views-pm', [
      'access bakers dashboard', 'view bb_conductor', 'view bb_ticket',
    ]);
    $this->addMembership($this->fixture('a', 'bb_workspace'), $account, ['member']);
    // BB-462 D4/D7: project visibility now follows team membership, not
    // direct project OG membership, which stops existing entirely once
    // BB-462 Phase 3 deregisters bb_project as an OG group.
    $this->addMembership($this->fixture('a', 'bb_team'), $account, []);
    return $account;
  }

  /**
   * Executes a View as the given account and returns the row entity ids.
   *
   * @param string $view_id
   *   The View to execute.
   * @param \Drupal\user\UserInterface $account
   *   The account to execute as.
   *
   * @return array<int>
   *   The ids of the returned rows, ascending.
   */
  private function executeViewAs(string $view_id, UserInterface $account): array {
    $switcher = $this->container->get('account_switcher');
    $switcher->switchTo($account);
    try {
      $view = Views::getView($view_id);
      self::assertNotNull($view, "The `$view_id` view exists.");
      $view->execute();
      $ids = [];
      foreach ($view->result as $row) {
        if ($row->_entity !== NULL) {
          $ids[] = (int) $row->_entity->id();
        }
        else {
          // Test-local Views may omit `_entity` and expose only the base id.
          // @phpstan-ignore property.notFound
          $ids[] = (int) $row->id;
        }
      }
    }
    finally {
      $switcher->switchBack();
    }
    sort($ids);
    return $ids;
  }

}
