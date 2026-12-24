<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_core\Kernel\WorkspaceReadScopeTestTrait;
use Drupal\bb_api_key\Form\VpnSharingForm;
use Drupal\bb_core\Access\VpnSharing;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Admins of two workspaces agree to share a private network; either ends it.
 */
#[Group('bb_core')]
#[Group('bb_api_key')]
#[RunTestsInSeparateProcesses]
final class VpnSharingFormTest extends KernelTestBase {

  use WorkspaceReadScopeTestTrait;

  private const SERVER = 'https://vpn.example.test';

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'serialization', 'options', 'image', 'file',
    'text', 'link', 'filter', 'field', 'state_machine', 'entity', 'og',
    'consumers', 'simple_oauth', 'views', 'path_alias', 'island', 'bb_core', 'bb_api_key',
  ];

  /**
   * A service account of side a.
   */
  private UserInterface $bot;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('consumer');
    $this->installEntitySchema('oauth2_token');
    $this->installReadScopeEnvironment();
    $this->installConfig(['bb_api_key']);
    $this->buildTwoWorkspaceWorld();
    $this->fixture('a', 'bb_workspace')->set('slug', 'side-a')->set('vpn_login_server', self::SERVER)->save();
    $this->fixture('b', 'bb_workspace')->set('slug', 'side-b')->save();
    $this->bot = $this->serviceAccount('bot', 'a');
  }

  /**
   * Only an admin of the workspace reaches its form.
   */
  public function testOnlyWorkspaceAdminsReachTheForm(): void {
    foreach (['a', 'b'] as $side) {
      $workspace = $this->workspace($side);
      $lead = $this->createAccount("lead-$side");
      $this->addMembership($workspace, $lead, ['lead']);
      $contributor = $this->createAccount("contributor-$side");
      $this->addMembership($workspace, $contributor, ['contributor']);
      $foreign = $this->createAccount("foreign-$side");
      $this->addMembership($this->workspace($side === 'a' ? 'b' : 'a'), $foreign, ['lead']);

      self::assertTrue($this->reaches($lead, $workspace));
      self::assertFalse($this->reaches($contributor, $workspace));
      self::assertFalse($this->reaches($foreign, $workspace));
    }
  }

  /**
   * The code shows whose network it is; only the confirmation attaches.
   */
  public function testCodeAndConfirmationAttach(): void {
    $code = $this->code();
    $asked = $this->submit('b', 'Continue', ['code' => " $code "]);
    self::assertSame([], $asked->getErrors());
    self::assertSame($this->workspace('a')->uuid(), $asked->get('owner'));
    $this->assertAttached(FALSE);

    self::assertSame([], $this->confirm('b', $code)->getErrors());
    $this->assertAttached(TRUE);

    // The code worked once.
    $this->submit('b', 'Detach');
    $this->assertAttached(FALSE);
    self::assertNotSame([], $this->submit('b', 'Continue', ['code' => $code])->getErrors());
    self::assertNotSame([], $this->confirm('b', $code)->getErrors());
    $this->assertAttached(FALSE);
  }

  /**
   * A detach ends the open codes of that owner for that workspace only.
   */
  public function testDetachEndsLeftoverCodes(): void {
    $third = $this->third();
    $other = (string) $this->invite('third')->get('code');
    $leftover = $this->code();
    self::assertSame([], $this->confirm('b', $this->code())->getErrors());
    $this->assertAttached(TRUE);

    $this->submit('a', NULL, ['detach_' . $this->workspace('b')->id() => 'Detach']);
    $this->assertAttached(FALSE);
    self::assertNotSame([], $this->submit('b', 'Continue', ['code' => $leftover])->getErrors());
    self::assertNotSame([], $this->confirm('b', $leftover)->getErrors());
    $this->assertAttached(FALSE);

    $owner = $this->container->get(VpnSharing::class)->inviter($third, $other);
    self::assertSame($this->workspace('a')->id(), $owner->id());
    // A new code is a new agreement.
    self::assertSame([], $this->confirm('b', $this->code())->getErrors());
    $this->assertAttached(TRUE);
  }

  /**
   * The confirmation is of the network the admin was shown.
   */
  public function testConfirmationOfAnotherNetworkIsRefused(): void {
    $code = $this->code();
    self::assertNotSame([], $this->confirm('b', $code, 'another-workspace')->getErrors());
    $this->assertAttached(FALSE);
  }

  /**
   * A code works for 24 hours, and only its hash is stored.
   */
  public function testCodeExpiresAndIsStoredAsHash(): void {
    $code = $this->code();
    $rows = $this->container->get('database')->select('key_value_expire', 'k')->fields('k', ['name', 'value', 'expire'])
      ->condition('collection', 'bb_core.vpn_invite')->execute()?->fetchAll() ?? [];
    self::assertCount(1, $rows);
    self::assertEqualsWithDelta(time() + 86400, (int) $rows[0]->expire, 10);
    self::assertStringNotContainsString($code, $rows[0]->name . $rows[0]->value);

    $this->container->get('database')->update('key_value_expire')->fields(['expire' => 1])->execute();
    self::assertNotSame([], $this->submit('b', 'Continue', ['code' => $code])->getErrors());
  }

  /**
   * An unknown handle gets a code like any other; it only opens nothing.
   */
  public function testUnknownHandleLooksTheSame(): void {
    $unknown = $this->invite('no-such-workspace');
    self::assertSame([], $unknown->getErrors());
    self::assertSame(strlen($this->code()), strlen((string) $unknown->get('code')));
    self::assertNotSame([], $this->submit('b', 'Continue', ['code' => (string) $unknown->get('code')])->getErrors());
  }

  /**
   * A code for another workspace is refused with the same words as a wrong one.
   */
  public function testCodeForAnotherWorkspaceIsRefused(): void {
    $this->third();
    $code = (string) $this->invite('third')->get('code');

    $refused = $this->submit('b', 'Continue', ['code' => $code])->getErrors();
    self::assertNotSame([], $refused);
    self::assertEquals($this->submit('b', 'Continue', ['code' => 'wrong'])->getErrors(), $refused);
  }

  /**
   * A network needs an account of its own workspace for the sync.
   */
  public function testSyncAccountIsOneOfTheOwnersServiceAccounts(): void {
    $foreign = $this->serviceAccount('foreign-bot', 'b');
    foreach ([$foreign->id(), $this->worldOwner->id(), ''] as $account) {
      self::assertNotSame([], $this->invite('side-b', (string) $account)->getErrors());
    }
    $this->code();
    self::assertSame((int) $this->bot->id(), (int) $this->workspace('a')->get('vpn_sync_account')->target_id);
  }

  /**
   * A workspace with its own network or attached ones attaches to none.
   */
  public function testNoChainsAndNoOwnNetwork(): void {
    $code = $this->code();
    $this->workspace('b')->set('vpn_login_server', 'https://own.example.test')->save();
    $this->confirm('b', $code);
    self::assertTrue($this->workspace('b')->get('vpn_network')->isEmpty());
    $this->workspace('b')->set('vpn_login_server', NULL)->save();

    // The owner attached itself elsewhere after it gave the code out.
    $third = $this->third();
    $this->workspace('a')->set('vpn_network', $third->id())->save();
    self::assertNotSame([], $this->submit('b', 'Continue', ['code' => $code])->getErrors());
    $this->workspace('a')->set('vpn_network', NULL)->save();

    // With somebody attached, a cleared address does not open the way either.
    $this->confirm('b', $code);
    $this->assertAttached(TRUE);
    $this->workspace('a')->set('vpn_login_server', NULL)->save();
    self::assertArrayNotHasKey('code', $this->build('a'));
  }

  /**
   * The owner detaches one workspace; a repeated request detaches no other.
   */
  public function testOwnerDetachesOneWorkspace(): void {
    $third = $this->third();
    $this->confirm('b', $this->code());
    $third->set('vpn_network', $this->workspace('a')->id())->set('vpn_login_server', self::SERVER)->save();

    $button = 'detach_' . $this->workspace('b')->id();
    $seen = $this->build('a')['seen']['#value'];
    $this->submit('a', NULL, [$button => 'Detach', 'seen' => $seen]);
    $this->assertAttached(FALSE);
    $attached = fn (): bool => !$this->stored($third)->get('vpn_network')->isEmpty();
    self::assertTrue($attached());

    self::assertNotSame([], $this->submit('a', NULL, [$button => 'Detach', 'seen' => $seen])->getErrors());
    self::assertTrue($attached(), 'a repeated request');
  }

  /**
   * Asserts whether side b is attached to side a, with its address.
   */
  private function assertAttached(bool $attached): void {
    $side_b = $this->workspace('b');
    self::assertSame($attached ? $this->workspace('a')->id() : NULL, $side_b->get('vpn_network')->target_id);
    self::assertSame($attached ? self::SERVER : NULL, $side_b->get('vpn_login_server')->value);
  }

  /**
   * Creates a code for side b.
   */
  private function code(): string {
    $state = $this->invite('side-b');
    self::assertSame([], $state->getErrors());
    self::assertFalse($state->isCached());
    $code = $state->get('code');
    self::assertIsString($code);
    return $code;
  }

  /**
   * Asks for a code as an admin of side a.
   */
  private function invite(string $handle, ?string $sync_account = NULL): FormStateInterface {
    $sync_account ??= (string) $this->bot->id();
    return $this->submit('a', 'Create code', ['handle' => $handle, 'sync_account' => $sync_account]);
  }

  /**
   * Confirms the network a code belongs to.
   */
  private function confirm(string $side, string $code, ?string $owner = NULL): FormStateInterface {
    return $this->submit($side, 'Attach', ['code' => $code, 'owner' => $owner ?? $this->workspace('a')->uuid()]);
  }

  /**
   * A side's workspace as stored.
   */
  private function workspace(string $side): BbWorkspaceInterface {
    return $this->stored($this->fixture($side, 'bb_workspace'));
  }

  /**
   * A workspace as stored.
   */
  private function stored(EntityInterface $workspace): BbWorkspaceInterface {
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_workspace')->loadUnchanged($workspace->id());
    self::assertInstanceOf(BbWorkspaceInterface::class, $stored);
    return $stored;
  }

  /**
   * Creates a third workspace.
   */
  private function third(): BbWorkspaceInterface {
    $workspace = $this->createEntity('bb_workspace', [
      'name' => 'Third',
      'slug' => 'third',
      'owner_user_id' => $this->worldOwner->id(),
    ]);
    self::assertInstanceOf(BbWorkspaceInterface::class, $workspace);
    return $workspace;
  }

  /**
   * Creates a service account that is a member of a side.
   */
  private function serviceAccount(string $name, string $side): UserInterface {
    $account = User::create([
      'name' => $name,
      'status' => 1,
      'bb_service_workspace' => $this->fixture($side, 'bb_workspace')->id(),
    ]);
    $account->save();
    $this->addMembership($this->fixture($side, 'bb_workspace'), $account, ['contributor']);
    return $account;
  }

  /**
   * Whether an account reaches a workspace's form.
   */
  private function reaches(AccountInterface $account, BbWorkspaceInterface $workspace): bool {
    return Url::fromRoute('bb_api_key.vpn_sharing', ['bb_workspace' => $workspace->getSlug()])->access($account);
  }

  /**
   * Builds a side's form.
   *
   * @return array<string, mixed>
   *   The form.
   */
  private function build(string $side): array {
    $state = (new FormState())->addBuildInfo('args', [$this->workspace($side)]);
    return $this->container->get('form_builder')->buildForm(VpnSharingForm::class, $state);
  }

  /**
   * Presses a button of a side's form.
   *
   * @param string $side
   *   The side.
   * @param string|null $button
   *   The button's label, or NULL when the values name it.
   * @param array<string, string|null> $values
   *   The posted values.
   */
  private function submit(string $side, ?string $button, array $values = []): FormStateInterface {
    $values += ['seen' => $this->build($side)['seen']['#value']] + ($button === NULL ? [] : ['op' => $button]);
    $state = (new FormState())->addBuildInfo('args', [$this->workspace($side)])->setValues($values);
    $this->container->get('form_builder')->submitForm(VpnSharingForm::class, $state);
    return $state;
  }

}
