<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Basic credentials a protecting proxy forwards, through the real kernel.
 *
 * Cookie-only routes ignore them; routes that list basic_auth still decide.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ForwardedBasicAuthTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'options', 'entity', 'state_machine', 'field', 'og',
    'serialization', 'file', 'image', 'jsonapi', 'link', 'text', 'filter', 'basic_auth',
    'basic_auth_test', 'bb_core',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'og_membership', 'bb_workspace'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user']);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $this->config('system.theme')->set('default', 'bb_theme')->save();
    $this->container->get('router.builder')->rebuild();
    $this->container->get('entity_type.manager')->getStorage('user')
      ->create(['name' => 'basic-user', 'pass' => 'secret', 'status' => 1])
      ->save();
  }

  /**
   * The login page answers a proxy's own credentials instead of denying them.
   */
  public function testCookieRouteIgnoresForeignCredentials(): void {
    self::assertSame(200, $this->get('/user/login', 'proxy-user', 'proxy-pass')->getStatusCode());
  }

  /**
   * A route that lists basic_auth still authenticates and refuses.
   */
  public function testBasicAuthRouteUnchanged(): void {
    self::assertSame(200, $this->get('/basic_auth_test/state/modify', 'basic-user', 'secret')->getStatusCode());
    self::assertSame(403, $this->get('/basic_auth_test/state/modify', 'basic-user', 'wrong')->getStatusCode());
  }

  /**
   * Sends a GET with Basic credentials through the HTTP kernel.
   */
  private function get(string $path, string $user, string $pass): Response {
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $request = Request::create($path, 'GET', [], [], [], ['PHP_AUTH_USER' => $user, 'PHP_AUTH_PW' => $pass]);
    $response = $this->container->get('http_kernel')->handle($request);
    $this->container->get('request_stack')->pop();
    return $response;
  }

}
