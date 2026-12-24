<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\bb_api_key\ApiKeyManager;
use Drupal\user\Entity\User;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * The shipped key list shows the path user's own managed keys only.
 */
#[Group('bb_core')]
#[Group('bb_api_key')]
#[RunTestsInSeparateProcesses]
final class ApiKeyListingTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'serialization', 'options', 'image', 'file',
    'text', 'link', 'filter', 'state_machine',
    'consumers', 'simple_oauth', 'views', 'path_alias', 'bb_core', 'bb_api_key',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('consumer');
    $this->installEntitySchema('oauth2_token');
    $this->installEntitySchema('path_alias');
    // The row link's path passes the workspace path processor.
    $this->installEntitySchema('bb_workspace');
    $this->installConfig(['user', 'simple_oauth']);
    $this->container->get('entity_type.manager')->getStorage('oauth2_scope')->create([
      'id' => 'bb_session',
      'name' => 'bb:session',
      'grant_types' => ['client_credentials' => ['status' => TRUE]],
      'umbrella' => TRUE,
    ])->save();
    $data = Yaml::decode((string) file_get_contents(DRUPAL_ROOT . '/../config/sync/views.view.bb_api_keys.yml'));
    // The page's layout extender belongs to display_builder, not under test.
    unset($data['display']['page']['display_options']['display_extenders']);
    $this->container->get('entity_type.manager')->getStorage('view')->create($data)->save();
  }

  /**
   * Another account's keys and ordinary consumers never appear.
   */
  public function testListIsScopedToThePathUser(): void {
    $this->createUser();
    $owner = $this->createUser();
    self::assertInstanceOf(User::class, $owner);
    $other = $this->createUser();
    self::assertInstanceOf(User::class, $other);
    $manager = $this->container->get(ApiKeyManager::class);
    $expires = $this->container->get('datetime.time')->getCurrentTime() + 86400;
    $manager->create($owner, 'Mine', $expires);
    $manager->create($other, 'Theirs', $expires);
    $this->container->get('entity_type.manager')->getStorage('consumer')->create([
      'client_id' => 'bakers-legacy',
      'label' => 'Legacy',
      'secret' => 's',
      'owner_id' => $owner->id(),
      'user_id' => $owner->id(),
      'confidential' => TRUE,
      'grant_types' => ['client_credentials'],
    ])->save();

    $this->setCurrentUser($owner);
    // The default-user argument reads the user from the page path.
    $this->container->get('request_stack')->push(Request::create('/user/' . $owner->id() . '/api-keys'));
    $view = Views::getView('bb_api_keys');
    self::assertNotNull($view);
    $view->setDisplay('page');
    $view->setArguments([(string) $owner->id()]);
    $view->execute();
    $this->container->get('request_stack')->pop();

    $labels = array_map(static fn ($row): string => (string) $row->_entity->label(), $view->result);
    self::assertSame(['Mine'], $labels);
  }

  /**
   * The label opens no key page; Revoke opens its dialog over the list.
   */
  public function testRowOffersRevokeAndOpensNoKeyPage(): void {
    // The row's date cells are the theme's components. Installing it
    // rebuilds the container, so it comes before the view.
    $this->container->get('theme_installer')->install(['bb_theme']);
    $this->config('system.theme')->set('default', 'bb_theme')->save();
    $this->createUser();
    $owner = $this->createUser();
    self::assertInstanceOf(User::class, $owner);
    $key = $this->container->get(ApiKeyManager::class)->create($owner, 'Mine', $this->container->get('datetime.time')->getCurrentTime() + 86400)['consumer'];
    $this->setCurrentUser($owner);
    $list = '/user/' . $owner->id() . '/api-keys';
    $this->container->get('request_stack')->push(Request::create($list));
    $view = Views::getView('bb_api_keys');
    self::assertNotNull($view);
    $view->setDisplay('page');
    $view->setArguments([(string) $owner->id()]);
    $view->execute();
    $view->style_plugin->render();
    $row = '';
    foreach (array_keys($view->field) as $field) {
      $row .= (string) $view->style_plugin->getField(0, $field);
    }
    $this->container->get('request_stack')->pop();

    preg_match_all('/<a\s[^>]*href="([^"]*)"/', $row, $links);
    $delete = $list . '/' . $key->id() . '/delete';
    self::assertSame([$delete], $links[1], 'The one link is the Revoke confirmation.');
    self::assertSame([], $this->container->get('router.route_provider')->getRoutesByNames(['bb_api_key.view']), 'a key has no page');
    self::assertStringContainsString('<time', $row, 'a dated key shows its expiry');
    self::assertStringNotContainsString('Never', $row);
    self::assertStringContainsString('>Revoke<', $row);
    self::assertMatchesRegularExpression('#data-hx-get="' . preg_quote($delete, '#') . '\?[^"]*_wrapper_format=island_dialog#', $row, 'Revoke opens the dialog over the list');
  }

  /**
   * A permanent key is active and never expires; a damaged one is expired.
   */
  public function testPermanentKeyIsListedAsNeverExpiring(): void {
    $this->container->get('theme_installer')->install(['bb_theme']);
    $this->config('system.theme')->set('default', 'bb_theme')->save();
    $this->createUser();
    $owner = $this->createUser();
    self::assertInstanceOf(User::class, $owner);
    $manager = $this->container->get(ApiKeyManager::class);
    $manager->create($owner, 'Permanent', NULL);
    $manager->create($owner, 'Damaged', NULL)['consumer']->set('bb_expires', NULL)->save();
    $this->setCurrentUser($owner);
    $this->container->get('request_stack')->push(Request::create('/user/' . $owner->id() . '/api-keys'));
    $view = Views::getView('bb_api_keys');
    self::assertNotNull($view);
    $view->setDisplay('page');
    $view->setArguments([(string) $owner->id()]);
    $view->execute();
    $view->style_plugin->render();
    $cells = [];
    foreach ($view->result as $index => $row) {
      foreach (['bb_expires', 'bb_api_key_status'] as $field) {
        $cells[(string) $row->_entity->label()][$field] = trim(strip_tags((string) $view->style_plugin->getField($index, $field)));
      }
    }
    $this->container->get('request_stack')->pop();

    ksort($cells);
    self::assertSame([
      'Damaged' => ['bb_expires' => '', 'bb_api_key_status' => 'Expired'],
      'Permanent' => ['bb_expires' => 'Never', 'bb_api_key_status' => 'Active'],
    ], $cells);
  }

}
