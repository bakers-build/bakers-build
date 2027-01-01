<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_oauth_device\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_oauth_device\Form\DeviceSignOutForm;
use Drupal\simple_oauth\Entity\Oauth2Token;
use Drupal\user\Entity\User;
use Drupal\views\Entity\View;
use Drupal\views\ViewExecutable;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * A person's confirmed devices: what links their tokens, and signing one out.
 */
#[Group('bb_oauth_device')]
#[RunTestsInSeparateProcesses]
final class DeviceSignOutTest extends DeviceFlowTestBase {

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'link', 'state_machine', 'views', 'path_alias', 'simple_oauth_21',
    'simple_oauth_server_metadata', 'bb_core',
  ];

  /**
   * The client every device here signs in with.
   */
  private const CLIENT = 'device-refresh';

  /**
   * The signed-in person, never uid 1.
   */
  protected User $person;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('bb_workspace');
    $data = Yaml::decode((string) file_get_contents(DRUPAL_ROOT . '/../config/sync/views.view.bb_devices.yml'));
    // The page's layout extender belongs to display_builder, not under test.
    unset($data['display']['page']['display_options']['display_extenders']);
    View::create($data)->save();
    $this->container->get('router.builder')->rebuild();
    $this->createDeviceConsumer(self::CLIENT, ['device_code', 'refresh_token'], 600);
    $this->drupalCreateUser([]);
    $person = $this->drupalCreateUser(['grant simple_oauth codes', 'access content']);
    $this->assertInstanceOf(User::class, $person);
    $this->person = $person;
    $this->setCurrentUser($person);
  }

  /**
   * The device's ID, name and sign-in time stay with it over renewals.
   */
  public function testDeviceSurvivesRenewals(): void {
    $before = time();
    $tokens = $this->confirmDevice('cw-framework');
    $first = $this->latestToken('refresh_token');
    $id = $first->get('bb_device_id')->value;
    $this->assertNotEmpty($id);
    $this->assertSame('cw-framework', $first->get('bb_device_name')->value);
    $this->assertGreaterThanOrEqual($before, (int) $first->get('bb_device_signed_in')->value);
    $this->assertSame($id, $this->latestAccessToken()->get('bb_device_id')->value);

    $renewed = $this->renew($this->renew($tokens));
    $this->assertNotSame($tokens['refresh_token'], $renewed['refresh_token']);
    foreach (['refresh_token', 'access_token'] as $bundle) {
      $token = $this->latestToken($bundle);
      $this->assertSame($id, $token->get('bb_device_id')->value);
      $this->assertSame('cw-framework', $token->get('bb_device_name')->value);
      $this->assertSame($first->get('bb_device_signed_in')->value, $token->get('bb_device_signed_in')->value);
    }

    $this->confirmDevice(NULL);
    $other = $this->latestToken('refresh_token');
    $this->assertNotSame($id, $other->get('bb_device_id')->value);
    $this->assertNull($other->get('bb_device_name')->value);
  }

  /**
   * A device code sent with spaces around it still signs in a listed device.
   */
  public function testPaddedCodeIsListed(): void {
    $body = $this->requestDeviceAuthorization(['client_id' => self::CLIENT, 'machine_label' => 'padded']);
    $this->submitVerificationForm($body['user_code'], 'confirm');
    $this->poll(' ' . $body['device_code'] . ' ', self::CLIENT);

    $id = $this->latestToken('refresh_token')->get('bb_device_id')->value;
    $this->assertNotEmpty($id);
    $this->assertSame($id, $this->latestAccessToken()->get('bb_device_id')->value);
    $this->assertSame(['padded'], $this->listedNames($this->person));
  }

  /**
   * Signing one device out stops both its tokens and leaves the other one.
   */
  public function testSignOutStopsOneDeviceOnly(): void {
    $lost = $this->confirmDevice('lost-laptop');
    $lostId = $this->latestToken('refresh_token')->get('bb_device_id')->value;
    $kept = $this->renew($this->confirmDevice('desk'));
    $this->assertSame(['desk', 'lost-laptop'], $this->listedNames($this->person));
    $this->assertTrue($this->accepted($lost));

    $this->signOut($lostId);

    $this->assertFalse($this->accepted($lost));
    $this->assertSame(400, $this->httpKernel->handle($this->renewal($lost))->getStatusCode());
    $this->assertSame(['desk'], $this->listedNames($this->person));
    $this->assertTrue($this->accepted($kept));
    $this->renew($kept);
  }

  /**
   * A row names the client, the machine and both times, never the token.
   */
  public function testRowDescribesTheDevice(): void {
    $this->confirmDevice('cw-framework');
    $token = $this->latestToken('refresh_token');
    $row = $this->renderedRow($this->person);
    $this->assertStringContainsString('cw-framework', $row);
    $this->assertStringContainsString(self::CLIENT, $row);
    $this->assertStringContainsString('/user/' . $this->person->id() . '/devices/' . $token->get('bb_device_id')->value . '/sign-out', $row);
    $this->assertStringNotContainsString((string) $token->get('value')->value, $row);
  }

  /**
   * Only the owner reaches the list and the form; anonymous gets neither.
   */
  public function testAccessIsTheOwnersAlone(): void {
    $this->confirmDevice('mine');
    $id = $this->latestToken('refresh_token')->get('bb_device_id')->value;
    $other = $this->drupalCreateUser(['access content', 'administer simple_oauth entities']);
    $this->assertInstanceOf(User::class, $other);
    $list = '/user/' . $this->person->id() . '/devices';
    $form = $list . '/' . $id . '/sign-out';

    $this->assertTrue($this->allowed($list, $this->person));
    $this->assertTrue($this->allowed($form, $this->person));
    foreach ([$other, User::getAnonymousUser()] as $account) {
      $this->assertFalse($this->allowed($list, $account));
      $this->assertFalse($this->allowed($form, $account));
    }
    // Another person's device on one's own path.
    $this->assertFalse($this->allowed('/user/' . $other->id() . '/devices/' . $id . '/sign-out', $other));

    // A form that got through anyway looks the device up as the account's own.
    $this->setCurrentUser($other);
    $this->signOut($id);
    $this->assertSame(['mine'], $this->listedNames($this->person));
  }

  /**
   * Devices from before the update are listed, and signed out completely.
   */
  public function testUpdateListsEarlierDevices(): void {
    $tokens = $this->confirmDevice('forgotten');
    $expired = $this->confirmDevice('expired');
    $this->latestToken('refresh_token')->set('expire', time() - 10)->save();
    $this->assertNotEmpty($expired);
    \Drupal::database()->update('oauth2_token')
      ->fields(['bb_device_id' => NULL, 'bb_device_name' => NULL, 'bb_device_signed_in' => NULL])
      ->execute();
    \Drupal::entityTypeManager()->getStorage('oauth2_token')->resetCache();
    $this->assertSame([], $this->listedNames($this->person));

    require_once DRUPAL_ROOT . '/modules/custom/bb_oauth_device/bb_oauth_device.install';
    bb_oauth_device_update_11001();

    $this->assertSame([''], $this->listedNames($this->person));
    $row = $this->renderedRow($this->person);
    $this->assertStringContainsString('Unnamed device', $row);
    $this->assertStringContainsString('Last renewed', $row);
    $this->assertStringNotContainsString('Signed in', $row);

    $this->assertTrue($this->accepted($tokens));
    [$device] = $this->devices($this->person);
    $this->signOut((string) $device->get('bb_device_id')->value);
    $this->assertFalse($this->accepted($tokens));
    $this->assertSame(400, $this->httpKernel->handle($this->renewal($tokens))->getStatusCode());
  }

  /**
   * Sign-ins saved in the same second each keep their own access token.
   */
  public function testUpdatePairsSignInsOfTheSameSecond(): void {
    $consumers = \Drupal::entityTypeManager()->getStorage('consumer')->loadByProperties(['client_id' => self::CLIENT]);
    $now = time();
    $tokens = [];
    foreach (['access_token 1', 'access_token 2', 'refresh_token 1', 'refresh_token 2'] as $value) {
      $tokens[$value] = Oauth2Token::create([
        'bundle' => strtok($value, ' '),
        'auth_user_id' => $this->person->id(),
        'client' => key($consumers),
        'value' => $value,
        'created' => $now,
        'expire' => $now + 600,
      ]);
      $tokens[$value]->save();
    }

    require_once DRUPAL_ROOT . '/modules/custom/bb_oauth_device/bb_oauth_device.install';
    bb_oauth_device_update_11001();

    $ids = array_map(static fn (Oauth2Token $token): ?string => Oauth2Token::load($token->id())?->get('bb_device_id')->value, $tokens);
    $this->assertNotEmpty($ids['refresh_token 1']);
    $this->assertNotSame($ids['refresh_token 1'], $ids['refresh_token 2']);
    $this->assertSame($ids['refresh_token 1'], $ids['access_token 1']);
    $this->assertSame($ids['refresh_token 2'], $ids['access_token 2']);
  }

  /**
   * A session without a device, such as a browser sign-in, is not listed.
   */
  public function testOtherSessionsAreNotListed(): void {
    $consumers = \Drupal::entityTypeManager()->getStorage('consumer')->loadByProperties(['client_id' => self::CLIENT]);
    $this->assertCount(1, $consumers);
    Oauth2Token::create([
      'bundle' => 'refresh_token',
      'auth_user_id' => $this->person->id(),
      'client' => key($consumers),
      'value' => 'browser',
      'expire' => time() + 600,
    ])->save();
    $this->assertSame([], $this->listedNames($this->person));
  }

  /**
   * The client's own logout through /oauth/revoke stops both tokens.
   */
  public function testClientRevokesItsOwnSession(): void {
    $tokens = $this->confirmDevice('cli');
    $kept = $this->confirmDevice('other');
    foreach (['refresh_token', 'access_token'] as $name) {
      $response = $this->httpKernel->handle(Request::create('/oauth/revoke', 'POST', [
        'token' => $tokens[$name],
        'token_type_hint' => $name,
        'client_id' => self::CLIENT,
      ]));
      $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }
    $this->assertFalse($this->accepted($tokens));
    $this->assertSame(400, $this->httpKernel->handle($this->renewal($tokens))->getStatusCode());
    $this->assertSame(['other'], $this->listedNames($this->person));
    $this->assertTrue($this->accepted($kept));
  }

  /**
   * The consent and the confirmed result link to the list.
   */
  public function testScreensLinkToTheDevices(): void {
    $href = 'href="/user/' . $this->person->id() . '/devices"';
    $body = $this->requestDeviceAuthorization(['client_id' => self::CLIENT]);
    $consent = $this->page('/oauth/device?user_code=' . $body['user_code']);
    $this->assertStringContainsString($href, $consent);
    $this->assertStringNotContainsString("You can't sign this device out yourself yet", $this->textOf($consent));
    $this->assertStringContainsString($href, $this->page('/oauth/device?done=confirmed'));
    $this->assertStringNotContainsString($href, $this->page('/oauth/device?done=denied'));
  }

  /**
   * A page's HTML.
   */
  private function page(string $path): string {
    return (string) $this->httpKernel->handle(Request::create($path))->getContent();
  }

  /**
   * Submits the sign-out form as the current account.
   */
  private function signOut(string $device): void {
    $form_state = new FormState();
    $form_state->addBuildInfo('args', [$device]);
    $form_state->setValue('confirm', 1);
    $this->container->get('form_builder')->submitForm(DeviceSignOutForm::class, $form_state);
    $this->assertSame([], $form_state->getErrors());
  }

  /**
   * Whether an account may open a path.
   */
  private function allowed(string $path, AccountInterface $account): bool {
    $request = Request::create($path);
    $request->attributes->add($this->container->get('router.no_access_checks')->matchRequest($request));
    return $this->container->get('access_manager')->checkRequest($request, $account);
  }

  /**
   * Whether the site still accepts a session's access token.
   */
  private function accepted(array $tokens): bool {
    $request = Request::create('/');
    $request->headers->set('Authorization', 'Bearer ' . $tokens['access_token']);
    try {
      return $this->container->get('simple_oauth.authentication.simple_oauth')->authenticate($request) !== NULL;
    }
    catch (HttpExceptionInterface) {
      return FALSE;
    }
  }

  /**
   * The list of an account's devices, executed.
   */
  private function listing(User $user): ViewExecutable {
    $request = Request::create('/user/' . $user->id() . '/devices');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $view = Views::getView('bb_devices');
    $this->assertInstanceOf(ViewExecutable::class, $view);
    $view->setDisplay('page');
    $view->setArguments([(string) $user->id()]);
    $view->execute();
    return $view;
  }

  /**
   * The refresh tokens the list shows.
   *
   * @return \Drupal\simple_oauth\Entity\Oauth2Token[]
   *   One per listed device.
   */
  private function devices(User $user): array {
    $view = $this->listing($user);
    $this->container->get('request_stack')->pop();
    $tokens = array_map(static fn ($row) => $row->_entity, $view->result);
    $this->assertContainsOnlyInstancesOf(Oauth2Token::class, $tokens);
    return $tokens;
  }

  /**
   * The machine names the list shows, sorted.
   *
   * @return string[]
   *   One per listed device, empty for an unnamed one.
   */
  private function listedNames(User $user): array {
    $names = array_map(static fn (Oauth2Token $token): string => (string) $token->get('bb_device_name')->value, $this->devices($user));
    sort($names);
    return $names;
  }

  /**
   * The list as the page renders it.
   */
  private function renderedRow(User $user): string {
    $view = $this->listing($user);
    $build = $view->render();
    $html = (string) $this->container->get('renderer')->renderRoot($build);
    $this->container->get('request_stack')->pop();
    return $html;
  }

  /**
   * Confirms a device sign-in as the current person; returns its tokens.
   */
  private function confirmDevice(?string $machine): array {
    $body = $this->requestDeviceAuthorization(['client_id' => self::CLIENT] + ($machine === NULL ? [] : ['machine_label' => $machine]));
    $this->submitVerificationForm($body['user_code'], 'confirm');
    return $this->poll($body['device_code'], self::CLIENT);
  }

  /**
   * Renews a session the way the CLI does; returns the new tokens.
   */
  private function renew(array $tokens): array {
    $response = $this->httpKernel->handle($this->renewal($tokens));
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    return Json::decode((string) $response->getContent());
  }

  /**
   * The renewal request for a session's refresh token.
   */
  private function renewal(array $tokens): Request {
    return Request::create('/oauth/token', 'POST', [
      'grant_type' => 'refresh_token',
      'refresh_token' => $tokens['refresh_token'],
      'client_id' => self::CLIENT,
    ]);
  }

}
