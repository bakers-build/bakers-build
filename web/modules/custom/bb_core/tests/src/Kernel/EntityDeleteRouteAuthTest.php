<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Web delete routes accept a browser session only, never a bearer token.
 *
 * Basic auth is a non-global provider, so a route that does not list it in
 * `_auth` rejects such a request with 403. OAuth2 is global: only a route
 * whose `_auth` leaves it out refuses a bearer.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class EntityDeleteRouteAuthTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og', 'link', 'text', 'filter', 'views', 'bb_core',
    'serialization', 'path_alias', 'consumers', 'simple_oauth',
  ];

  /**
   * No delete form route opts into a machine authentication provider.
   */
  public function testDeleteRoutesAreCookieOnly(): void {
    $this->container->get('router.builder')->rebuild();
    $routes = $this->container->get('router.route_provider');
    $checked = [];
    foreach ($this->container->get('entity_type.manager')->getDefinitions() as $id => $definition) {
      if (!str_starts_with($id, 'bb_') || !$definition->hasLinkTemplate('delete-form')) {
        continue;
      }
      $route = $routes->getRouteByName("entity.$id.delete_form");
      $auth = (array) ($route->getOption('_auth') ?? []);
      self::assertSame([], array_intersect($auth, ['basic_auth', 'oauth2']), "$id delete form accepts no bearer");
      $checked[] = $id;
    }
    // Guards the loop against silently checking nothing.
    self::assertContains('bb_term', $checked);
    self::assertContains('bb_invite', $checked);
    self::assertContains('bb_project', $checked);
  }

  /**
   * The machine delete and disable forms refuse a bearer token.
   *
   * Core's authentication subscriber answers 403 when the request's provider
   * does not apply to the route.
   */
  public function testMachineRemovalRoutesRefuseBearer(): void {
    $this->container->get('router.builder')->rebuild();
    $routes = $this->container->get('router.route_provider');
    $authentication = $this->container->get('authentication');
    foreach (['delete' => 'entity.bb_machine.delete_form', 'disable' => 'entity.bb_machine.disable_form'] as $operation => $name) {
      $route = $routes->getRouteByName($name);
      $bearer = Request::create("/user/2/machine/1/$operation");
      $bearer->headers->set('Authorization', 'Bearer token');
      $bearer->attributes->set(RouteObjectInterface::ROUTE_OBJECT, $route);
      self::assertFalse($authentication->appliesToRoutedRequest($bearer, TRUE), "$operation refuses a bearer");
      $cookie = Request::create("/user/2/machine/1/$operation");
      $cookie->cookies->set($this->container->get('session_configuration')->getOptions($cookie)['name'], 'session');
      $cookie->attributes->set(RouteObjectInterface::ROUTE_OBJECT, $route);
      self::assertTrue($authentication->appliesToRoutedRequest($cookie, TRUE), "$operation accepts the session cookie");
    }
  }

}
