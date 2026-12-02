<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_login\Kernel;

use Drupal\bb_login\Controller\BbOneTimeLoginController;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\PageCache\ChainRequestPolicy;
use Drupal\KernelTests\KernelTestBase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The login page parks its destination even when the page cache is warm.
 *
 * DDEV swaps the dynamic page cache for a null backend, so every local GET
 * rebuilt the form; production served the cached page and skipped the
 * parking, and a Google sign-in from the device page landed on the workspace.
 *
 * @group bb_login
 */
final class LoginDestinationCachedPageTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var array<int, string>
   */
  protected static $modules = [
    'system',
    'user',
    'options',
    'ui_patterns',
    'file',
    'image',
    'dynamic_page_cache',
    'bb_core',
    'bb_login',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // Core's request policy refuses CLI requests, which a kernel test always
    // is; an empty chain abstains, so the cache runs as it does in production.
    $container->register('dynamic_page_cache_request_policy', ChainRequestPolicy::class);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('bb_workspace');
    $this->installConfig(['user', 'system']);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $this->config('system.theme')->set('default', 'bb_theme')->save();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * A second visitor's destination is parked although the page is cached.
   */
  public function testDestinationIsParkedOnCachedLoginPage(): void {
    $first = $this->openLogin('/oauth/device?user_code=AAAA-0001');
    self::assertSame('/oauth/device?user_code=AAAA-0001', $first->get(BbOneTimeLoginController::DESTINATION_KEY));

    $second = $this->openLogin('/oauth/device?user_code=BBBB-0002');
    self::assertSame('/oauth/device?user_code=BBBB-0002', $second->get(BbOneTimeLoginController::DESTINATION_KEY));
  }

  /**
   * Opens the login page in a fresh anonymous session and returns it.
   */
  private function openLogin(string $destination): Session {
    $session = new Session(new MockArraySessionStorage());
    $request = Request::create('/user/login', 'GET', ['destination' => $destination]);
    $request->setSession($session);
    $response = $this->container->get('http_kernel')->handle($request);
    self::assertSame(200, $response->getStatusCode());
    return $session;
  }

}
