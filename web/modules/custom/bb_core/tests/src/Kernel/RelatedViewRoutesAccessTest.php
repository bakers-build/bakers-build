<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * An account without any bakery is denied every page hosting a related view.
 *
 * The views themselves have no access plugin; the page's entity access is
 * the gate, so this pins it per host route. The comment route also serves
 * reviews, and the project's epics display renders on the project entity.
 * On a workspace route the denial reaches the browser as a 404
 * (BbWorkspaceAccessCheck).
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class RelatedViewRoutesAccessTest extends KernelTestBase {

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
    $this->buildTwoWorkspaceWorld();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * The host entity types of the related-record views.
   *
   * @return array<string, array{string}>
   *   One case per entity type.
   */
  public static function hosts(): array {
    $cases = [];
    foreach (['bb_ticket', 'bb_run', 'bb_comment', 'bb_project', 'bb_machine', 'bb_conductor', 'bb_team', 'bb_group'] as $type) {
      $cases[$type] = [$type];
    }
    return $cases;
  }

  /**
   * No bakery: the canonical route is denied; a lead is allowed.
   */
  #[DataProvider('hosts')]
  public function testNoBakeryIsDenied(string $entity_type_id): void {
    $entity = $this->fixture('a', $entity_type_id);
    $url = $entity->toUrl();
    $parameters = $url->getRouteParameters();
    // The outbound path processor adds the workspace; a route check needs it.
    $route = $this->container->get('router.route_provider')->getRouteByName($url->getRouteName());
    if (str_contains($route->getPath(), '{bb_workspace}')) {
      // The shared fixture names no slug.
      $this->fixture('a', 'bb_workspace')->set('slug', 'ws-a')->save();
      $parameters['bb_workspace'] = 'ws-a';
    }
    $allowed = $this->createAccount('lead');
    $this->addMembership($this->fixture('a', 'bb_workspace'), $allowed, ['lead']);
    $this->addMembership($this->fixture('a', 'bb_team'), $allowed, []);
    if ($entity_type_id === 'bb_machine') {
      // A machine page belongs to its owner, not to a workspace.
      $allowed = $entity->get('owner_user_id')->entity;
      self::assertInstanceOf(UserInterface::class, $allowed);
    }
    $access = $this->container->get('access_manager');

    self::assertTrue($access->checkNamedRoute($url->getRouteName(), $parameters, $allowed), 'The route resolves for an allowed account.');
    self::assertFalse($access->checkNamedRoute($url->getRouteName(), $parameters, $this->createAccount('no-bakery')));
  }

}
