<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_preview\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_inbox\Kernel\InboxWorldTrait;
use Drupal\bb_core\Access\MachineVisibilityInterface;
use Drupal\bb_core\Access\VpnSharing;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_preview\Resource\VpnJoinResource;
use Drupal\bb_preview\Resource\VpnSyncResource;
use Drupal\consumers\Entity\Consumer;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\og\Og;
use Drupal\simple_oauth\Authentication\TokenAuthUser;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Entity\Oauth2Token;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * What the policy sync of a workspace's own Headscale reads, and join requests.
 */
#[Group('bb_preview')]
#[RunTestsInSeparateProcesses]
final class VpnSyncTest extends KernelTestBase {

  use InboxWorldTrait;

  private const LOGIN = 'hskey-authreq-a0678f073016215cc7fd22f5';

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'field', 'filter', 'og', 'file', 'image',
    'serialization', 'jsonapi', 'jsonapi_resources',
    'consumers', 'simple_oauth', 'views', 'path_alias',
    'island', 'ui_patterns', 'bb_core', 'bb_api_key', 'bb_inbox', 'bb_addon', 'bb_preview',
  ];

  /**
   * A service account in the team of side a.
   */
  private UserInterface $bot;

  /**
   * Its machine.
   */
  private ContentEntityInterface $botBox;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('consumer');
    $this->installEntitySchema('oauth2_token');
    $this->buildInboxWorld();
    $this->installConfig(['bb_api_key']);
    $this->fixture('a', 'bb_workspace')
      ->set('slug', 'side-a')
      ->set('vpn_login_server', 'https://vpn.example.org')
      ->save();
    Role::load('authenticated')?->grantPermission('register bakers conductor')->save();
    $this->bot = $this->serviceAccount('bot');
    $this->botBox = $this->runner('bot-box', $this->bot);
  }

  /**
   * A developer gets the bot's machine with its viewers, all by UUID.
   */
  public function testDeveloperReadsMachinesViewersAndMembers(): void {
    $data = $this->sync($this->contributor);

    self::assertSame('https://vpn.example.org', $data['login_server']);
    self::assertSame(['bot-box'], array_column($data['machines'], 'machine_id'));
    self::assertNull($data['machines'][0]['login_id']);
    self::assertSame($this->botBox->uuid(), $data['machines'][0]['uuid']);
    self::assertEqualsCanonicalizing(
      // The world owner leads the workspace and sits in the team.
      [$this->bot->uuid(), $this->worldOwner->uuid(), $this->conductorOwner->uuid(), $this->contributor->uuid()],
      $data['machines'][0]['viewers'],
    );
    self::assertContains($this->guest->uuid(), $data['members']);
    self::assertNotContains($this->outsider->uuid(), $data['members']);
    self::assertStringNotContainsString('@', (string) json_encode($data['machines']));
  }

  /**
   * An opted-in machine is in its owner's answer, in no teammate's.
   */
  public function testMachinesFollowTheAccountsSight(): void {
    $this->optIn($this->runner('own-box', $this->conductorOwner));

    self::assertSame(['bot-box'], array_column($this->sync($this->contributor)['machines'], 'machine_id'));
    self::assertSame(['bot-box', 'own-box'], array_column($this->sync($this->conductorOwner)['machines'], 'machine_id'));
    self::assertSame([], $this->sync($this->guest)['machines']);
  }

  /**
   * A service account gets its teams' bot machines without becoming a viewer.
   */
  public function testServiceAccountGetsItsTeamsBotMachines(): void {
    $sync_bot = $this->serviceAccount('sync-bot');
    $this->runner('sync-box', $sync_bot);
    // A person's machine stays its owner's alone.
    $this->runner('own-box', $this->conductorOwner);

    $machines = array_column($this->sync($sync_bot)['machines'], NULL, 'machine_id');
    self::assertSame(['bot-box', 'sync-box'], array_keys($machines));
    self::assertNotContains($sync_bot->uuid(), $machines['bot-box']['viewers']);
    self::assertSame(
      array_column($this->sync($this->contributor)['machines'], 'viewers', 'machine_id')['bot-box'],
      $machines['bot-box']['viewers'],
    );
  }

  /**
   * With the opt-in a service account of the owner's team gets the machine.
   *
   * Only the owner is a viewer, and the runner's login reaches the sync.
   */
  public function testServiceAccountGetsAnOptedInMachineOfItsTeam(): void {
    $sync_bot = $this->serviceAccount('sync-bot');
    $own = $this->optIn($this->runner('own-box', $this->conductorOwner))->set('ssh_user', 'cw');
    $own->save();
    $this->join($this->conductorOwner, 'own-box');

    $machines = array_column($this->sync($sync_bot)['machines'], NULL, 'machine_id');
    self::assertSame(['bot-box', 'own-box'], array_keys($machines));
    self::assertSame([
      'machine_id' => 'own-box',
      'uuid' => $own->uuid(),
      'viewers' => [$this->conductorOwner->uuid()],
      'login_id' => self::LOGIN,
      'ssh_user' => 'cw',
    ], $machines['own-box']);
    self::assertSame('bakers', $machines['bot-box']['ssh_user']);
  }

  /**
   * Without the opt-in a person's machine is in no answer and cannot join.
   */
  public function testPersonsMachineStaysOutWithoutTheOptIn(): void {
    $sync_bot = $this->serviceAccount('sync-bot');
    $this->runner('own-box', $this->conductorOwner);

    foreach ([$sync_bot, $this->conductorOwner] as $account) {
      self::assertSame(['bot-box'], array_column($this->sync($account)['machines'], 'machine_id'));
    }
    $this->expectException(ConflictHttpException::class);
    $this->expectExceptionMessage('Private network');
    $this->join($this->conductorOwner, 'own-box');
  }

  /**
   * Clearing the opt-in takes the machine out of the next answer.
   */
  public function testClearingTheOptInShowsInTheNextAnswer(): void {
    $sync_bot = $this->serviceAccount('sync-bot');
    $own = $this->optIn($this->runner('own-box', $this->conductorOwner));
    $this->join($this->conductorOwner, 'own-box');
    self::assertSame(['bot-box', 'own-box'], array_column($this->sync($sync_bot)['machines'], 'machine_id'));

    $own->set('vpn_opt_in', FALSE)->save();
    self::assertSame(['bot-box'], array_column($this->sync($sync_bot)['machines'], 'machine_id'));
  }

  /**
   * An opted-in machine needs a shared team and a runner in the workspace.
   */
  public function testOptedInMachineNeedsSharedTeamAndRunner(): void {
    $sync_bot = $this->serviceAccount('sync-bot');
    $this->optIn($this->createEntity('bb_machine', [
      'name' => 'idle',
      'host_key' => 'idle',
      'owner_user_id' => $this->conductorOwner->id(),
    ]));
    $this->optIn($this->runner('own-box', $this->conductorOwner));
    self::assertSame(['bot-box', 'own-box'], array_column($this->sync($sync_bot)['machines'], 'machine_id'));

    Og::getMembership($this->fixture('a', 'bb_team'), $this->conductorOwner)?->delete();
    self::assertSame(['bot-box'], array_column($this->sync($sync_bot)['machines'], 'machine_id'));
  }

  /**
   * Machines of other teams and other workspaces stay out.
   */
  public function testServiceAccountGetsNothingOfOtherTeamsOrWorkspaces(): void {
    $sync_bot = $this->serviceAccount('sync-bot');
    $other_bot = $this->serviceAccount('other-bot');
    Og::getMembership($this->fixture('a', 'bb_team'), $other_bot)?->delete();
    $other_team = $this->createEntity('bb_team', [
      'name' => 'Other team',
      'workspace_id' => $this->fixture('a', 'bb_workspace')->id(),
    ]);
    $this->addMembership($other_team, $other_bot);
    $this->runner('other-team-box', $other_bot);
    $this->runner('side-b-box', $this->bot, project: $this->fixture('b', 'bb_project'));

    self::assertSame(['bot-box'], array_column($this->sync($sync_bot)['machines'], 'machine_id'));
  }

  /**
   * A Reporter-only seat or a Guest rank gives a service account no machine.
   */
  public function testServiceAccountNeedsDeveloperSeat(): void {
    // Every seat comes first: a signed-in account may not change a bot's seat.
    $contributor = $this->serviceAccount('contributor-bot');
    $reporter = $this->serviceAccount('reporter-bot');
    $this->addMembership($this->fixture('a', 'bb_team'), $reporter, ['reporter']);
    $guest = $this->serviceAccount('guest-bot');
    $this->addMembership($this->fixture('a', 'bb_workspace'), $guest, ['guest']);

    self::assertSame(['bot-box'], array_column($this->sync($contributor)['machines'], 'machine_id'));
    self::assertSame([], $this->sync($reporter)['machines'], 'Reporter-only');
    self::assertSame([], $this->sync($guest)['machines'], 'Guest');
  }

  /**
   * A machine without a runner in the workspace is none of its business.
   */
  public function testMachineWithoutRunnerInTheWorkspaceIsLeftOut(): void {
    $this->createEntity('bb_machine', ['name' => 'idle', 'host_key' => 'idle', 'owner_user_id' => $this->bot->id()]);

    self::assertSame(['bot-box'], array_column($this->sync($this->contributor)['machines'], 'machine_id'));
  }

  /**
   * Losing sight and leaving the workspace show in the next answer.
   */
  public function testRevocationsShowInTheNextAnswer(): void {
    Og::getMembership($this->fixture('a', 'bb_team'), $this->contributor)?->delete();
    $machine = $this->sync($this->conductorOwner)['machines'][0];
    self::assertNotContains($this->contributor->uuid(), $machine['viewers']);
    self::assertSame([], $this->sync($this->contributor)['machines']);

    $this->guest->block()->save();
    self::assertNotContains($this->guest->uuid(), $this->sync($this->conductorOwner)['members']);
  }

  /**
   * A non-member is refused, as is an unknown workspace.
   */
  public function testNonMembersReadNothing(): void {
    $side_a = (string) $this->fixture('a', 'bb_workspace')->uuid();
    foreach ([[$this->outsider, $side_a], [$this->contributor, 'no-such-workspace']] as [$account, $workspace]) {
      try {
        $this->sync($account, $workspace);
        self::fail('read the data');
      }
      catch (AccessDeniedHttpException) {
        $this->addToAssertionCount(1);
      }
    }
  }

  /**
   * The account's one workspace with a login server is the answer's.
   *
   * Once the sync knows it, it names it and still reads it after an admin
   * cleared the login server.
   */
  public function testTheAccountsWorkspaceIsFoundAndReadAfterClearing(): void {
    $this->workspaceMember('b', $this->contributor, 'guest');
    $side_a = $this->fixture('a', 'bb_workspace');
    self::assertSame($side_a->uuid(), $this->post(VpnSyncResource::class, $this->contributor, [])->getId());

    $side_a->set('vpn_login_server', NULL)->save();
    $data = $this->sync($this->contributor, (string) $side_a->uuid());
    self::assertNull($data['login_server']);
    self::assertContains($this->guest->uuid(), $data['members']);
  }

  /**
   * Several workspaces with a login server, or none, are no answer.
   */
  public function testAmbiguousWorkspaceIsNamed(): void {
    $side_b = $this->fixture('b', 'bb_workspace');
    $side_b->set('vpn_login_server', 'https://vpn.other.test')->save();
    self::assertSame('https://vpn.example.org', $this->sync($this->contributor)['login_server'], "another workspace's login server");

    $this->workspaceMember('b', $this->contributor, 'guest');
    try {
      $this->sync($this->contributor);
      self::fail('chose a workspace');
    }
    catch (ConflictHttpException $e) {
      self::assertStringContainsString((string) $this->fixture('a', 'bb_workspace')->label(), $e->getMessage());
      self::assertStringContainsString((string) $side_b->label(), $e->getMessage());
    }

    $this->expectException(ConflictHttpException::class);
    $this->fixture('a', 'bb_workspace')->set('vpn_login_server', NULL)->save();
    $this->sync($this->guest);
  }

  /**
   * A waiting login reaches the sync, for the runner's own machine only.
   */
  public function testJoinRequestReachesTheSync(): void {
    // The machine named in the request is ignored.
    $this->join($this->bot, 'bot-box', ['machine_id' => 'other-box']);

    $machines = $this->sync($this->contributor)['machines'];
    self::assertSame([self::LOGIN], array_column($machines, 'login_id'));
    self::assertSame('bot-box', $machines[0]['machine_id']);
    // Reading does not remove it: a sync that failed reads it again.
    self::assertSame(self::LOGIN, $this->sync($this->contributor)['machines'][0]['login_id']);
  }

  /**
   * A join request is gone after two minutes.
   */
  public function testJoinRequestExpires(): void {
    $this->join($this->bot, 'bot-box');
    $expire = $this->container->get('database')->select('key_value_expire', 'k')
      ->fields('k', ['expire'])->condition('collection', 'bb_core.vpn_join')->execute()?->fetchField();
    self::assertEqualsWithDelta(time() + 120, (int) $expire, 10);
  }

  /**
   * Another user's runner is refused.
   */
  public function testJoinForAnothersRunnerIsRefused(): void {
    $this->expectException(AccessDeniedHttpException::class);
    $this->join($this->contributor, 'bot-box');
  }

  /**
   * An ID two machines of the workspace claim opens neither.
   */
  public function testDuplicateMachineIdIsRefusedAndLeftOut(): void {
    $this->runner('BOT-box', $this->conductorOwner, 'twin');

    self::assertSame([], $this->sync($this->conductorOwner)['machines']);
    $this->expectException(ConflictHttpException::class);
    $this->join($this->bot, 'bot-box');
  }

  /**
   * A login that waits for one machine cannot admit another one.
   */
  public function testLoginOfAnotherMachineIsRefused(): void {
    $this->optIn($this->runner('own-box', $this->conductorOwner));
    $this->join($this->bot, 'bot-box');
    // The runner repeats its own request.
    $this->join($this->bot, 'bot-box');
    try {
      $this->join($this->conductorOwner, 'own-box');
      self::fail('took the login of another machine');
    }
    catch (ConflictHttpException $e) {
      self::assertStringNotContainsString(self::LOGIN, $e->getMessage());
    }
    self::assertSame([self::LOGIN, NULL], array_column($this->sync($this->conductorOwner)['machines'], 'login_id'));
  }

  /**
   * The token a Headscale gets at a sign-in does not read the data.
   */
  public function testOnlySessionTokensReachTheSync(): void {
    Role::load('authenticated')?->grantPermission('access content')->save();
    foreach ([['bb_session', NULL], ['bb_session_access_content', 'bb_session']] as [$id, $parent]) {
      Oauth2Scope::create([
        'id' => $id,
        'name' => $id,
        'description' => $id,
        'umbrella' => $parent === NULL,
        'parent' => $parent,
        'granularity_id' => $parent === NULL ? NULL : 'permission',
        'granularity_configuration' => $parent === NULL ? NULL : ['permission' => 'access content'],
      ])->save();
    }
    $reaches = fn (AccountInterface $account): bool => $this->container->get('access_manager')->checkNamedRoute('bb_preview.vpn_sync', [], $account);

    self::assertTrue($reaches($this->contributor));
    self::assertTrue($reaches($this->tokenAccount($this->contributor, ['bb_session'])));
    self::assertFalse($reaches($this->tokenAccount($this->contributor, [])));
  }

  /**
   * A login ID is a plain token, never text for a URL.
   */
  public function testMalformedLoginIdIsRefused(): void {
    $this->expectException(UnprocessableEntityHttpException::class);
    $this->join($this->bot, 'bot-box', ['login_id' => '../user?x=1']);
  }

  /**
   * Without a login server there is nothing to join.
   */
  public function testNoLoginServerNoJoin(): void {
    $this->fixture('a', 'bb_workspace')->set('vpn_login_server', NULL)->save();
    $this->expectException(ConflictHttpException::class);
    $this->join($this->bot, 'bot-box');
  }

  /**
   * One answer holds the machines and members of every attached workspace.
   *
   * A machine of the attached one needs an owner who is a member there, and
   * the opt-in when that owner is a person.
   */
  public function testSharedNetworkHoldsEveryAttachedWorkspace(): void {
    $sync_bot = $this->serviceAccount('sync-bot');
    $side_b = $this->fixture('b', 'bb_project');
    $developer = $this->workspaceMember('b', $this->createAccount('developer-b'), 'contributor');
    $b_bot = $this->serviceAccount('b-bot', 'b');
    $this->runner('b-box', $b_bot, project: $side_b);
    $this->optIn($this->runner('b-own', $developer, project: $side_b));
    $this->runner('b-closed', $this->outsider, project: $side_b);
    $this->optIn($this->runner('b-stranger', $this->conductorOwner, project: $side_b));
    $this->attach($sync_bot);

    $data = $this->sync($sync_bot);
    $viewers = array_column($data['machines'], 'viewers', 'machine_id');
    self::assertSame('https://vpn.example.org', $data['login_server']);
    self::assertSame(['b-box', 'b-own', 'bot-box'], array_keys($viewers));
    self::assertSame(array_unique($data['members']), $data['members']);
    self::assertSame([$developer->uuid()], $viewers['b-own']);
    self::assertContains($developer->uuid(), $viewers['b-box']);
    self::assertNotContains($this->contributor->uuid(), $viewers['b-box']);
    self::assertContains($this->contributor->uuid(), $viewers['bot-box']);
    self::assertNotContains($developer->uuid(), $viewers['bot-box']);
    self::assertContains($this->guest->uuid(), $data['members']);
    self::assertContains($this->outsider->uuid(), $data['members']);
  }

  /**
   * Once a workspace is attached, only the named account gets the answer.
   */
  public function testOnlyTheSyncAccountReadsSharedNetwork(): void {
    $sync_bot = $this->serviceAccount('sync-bot');
    $this->attach($sync_bot);
    $side_a = (string) $this->fixture('a', 'bb_workspace')->uuid();
    $side_b = $this->fixture('b', 'bb_workspace');

    foreach ([$this->contributor, $this->worldOwner, $this->bot, $this->outsider] as $account) {
      foreach ([NULL, $side_a, (string) $side_b->uuid()] as $workspace) {
        try {
          $this->sync($account, $workspace);
          self::fail($account->getAccountName() . ' read the shared network');
        }
        catch (HttpExceptionInterface $e) {
          self::assertStringNotContainsString((string) $side_b->label(), $e->getMessage());
        }
      }
    }
    self::assertContains($this->outsider->uuid(), $this->sync($sync_bot, $side_a)['members']);
  }

  /**
   * After a detach only people of the remaining workspaces are members.
   */
  public function testDetachTakesTheWorkspaceOut(): void {
    $sync_bot = $this->serviceAccount('sync-bot');
    $this->workspaceMember('b', $this->contributor, 'contributor');
    $this->runner('b-box', $this->serviceAccount('b-bot', 'b'), project: $this->fixture('b', 'bb_project'));
    $side_b = $this->attach($sync_bot);
    self::assertSame(['b-box', 'bot-box'], array_column($this->sync($sync_bot)['machines'], 'machine_id'));

    $this->container->get(VpnSharing::class)->detach($side_b);
    $data = $this->sync($sync_bot);
    self::assertSame(['bot-box'], array_column($data['machines'], 'machine_id'));
    self::assertContains($this->contributor->uuid(), $data['members']);
    self::assertNotContains($this->outsider->uuid(), $data['members']);
  }

  /**
   * An attached workspace without members is an error, never a short answer.
   */
  public function testUnreadableAttachedWorkspaceIsAnError(): void {
    $sync_bot = $this->serviceAccount('sync-bot');
    $side_b = $this->attach($sync_bot);
    $memberships = $this->container->get('entity_type.manager')->getStorage('og_membership');
    $memberships->delete($memberships->loadByProperties([
      'entity_type' => 'bb_workspace',
      'entity_id' => (string) $side_b->id(),
    ]));

    try {
      $this->sync($sync_bot);
      self::fail('answered without the attached workspace');
    }
    catch (ServiceUnavailableHttpException $e) {
      self::assertStringNotContainsString((string) $side_b->label(), $e->getMessage());
    }
  }

  /**
   * An ID that two workspaces of the network use opens neither machine.
   */
  public function testDuplicateMachineIdAcrossWorkspacesIsRefused(): void {
    $sync_bot = $this->serviceAccount('sync-bot');
    $b_bot = $this->serviceAccount('b-bot', 'b');
    $this->runner('BOT-box', $b_bot, 'twin', $this->fixture('b', 'bb_project'));
    self::assertSame(['bot-box'], array_column($this->sync($sync_bot)['machines'], 'machine_id'));
    $side_b = $this->attach($sync_bot);

    self::assertSame([], $this->sync($sync_bot)['machines']);
    foreach ([[$this->bot, 'bot-box'], [$b_bot, 'twin']] as [$account, $runner]) {
      try {
        $this->join($account, $runner);
        self::fail("$runner joined");
      }
      catch (ConflictHttpException $e) {
        self::assertStringContainsString('more than once', $e->getMessage());
        self::assertStringNotContainsString((string) $side_b->label(), $e->getMessage());
        self::assertStringNotContainsString((string) $this->fixture('a', 'bb_workspace')->label(), $e->getMessage());
      }
    }
  }

  /**
   * A login from an attached workspace reaches the one sync.
   */
  public function testMachineOfAnAttachedWorkspaceJoins(): void {
    $sync_bot = $this->serviceAccount('sync-bot');
    $b_bot = $this->serviceAccount('b-bot', 'b');
    $this->runner('b-box', $b_bot, project: $this->fixture('b', 'bb_project'));
    $this->attach($sync_bot);

    $this->join($b_bot, 'b-box');
    self::assertSame(['b-box' => self::LOGIN, 'bot-box' => NULL], array_column($this->sync($sync_bot)['machines'], 'login_id', 'machine_id'));
    $this->expectException(ConflictHttpException::class);
    $this->join($this->bot, 'bot-box');
  }

  /**
   * Attaches side b to the network of side a.
   */
  private function attach(UserInterface $sync_account): BbWorkspaceInterface {
    $sharing = $this->container->get(VpnSharing::class);
    $owner = $this->fixture('a', 'bb_workspace');
    $side_b = $this->fixture('b', 'bb_workspace');
    self::assertInstanceOf(BbWorkspaceInterface::class, $owner);
    self::assertInstanceOf(BbWorkspaceInterface::class, $side_b);
    $owner->set('vpn_sync_account', $sync_account->id())->save();
    $side_b->set('slug', 'side-b')->save();
    $sharing->attach($side_b, $sharing->invite($owner, $side_b->getSlug()));
    return $side_b;
  }

  /**
   * Creates a service account in the team of a side, a Contributor there.
   */
  private function serviceAccount(string $name, string $side = 'a'): UserInterface {
    // The binding makes it a service account; it is fixed at creation.
    $account = User::create([
      'name' => $name,
      'status' => 1,
      'bb_service_workspace' => $this->fixture($side, 'bb_workspace')->id(),
    ]);
    $account->save();
    return $this->workspaceMember($side, $account, 'contributor');
  }

  /**
   * Creates a machine with a runner, on the side-a project by default.
   */
  private function runner(string $machine_id, UserInterface $owner, ?string $conductor_id = NULL, ?ContentEntityInterface $project = NULL): ContentEntityInterface {
    $machine = $this->createEntity('bb_machine', [
      'name' => $machine_id,
      'host_key' => $machine_id,
      'owner_user_id' => $owner->id(),
    ]);
    $runner = $this->createConductor($conductor_id ?? $machine_id, $owner)->set('machine', $machine->id());
    if ($project !== NULL) {
      $runner->set('project_id', $project->id());
    }
    $runner->save();
    return $machine;
  }

  /**
   * Puts a person's machine into the private network, as its owner does.
   */
  private function optIn(ContentEntityInterface $machine): ContentEntityInterface {
    $machine->set('vpn_opt_in', TRUE)->save();
    return $machine;
  }

  /**
   * An account signed in by an access token with these scopes.
   *
   * @param \Drupal\user\UserInterface $user
   *   The person.
   * @param list<string> $scopes
   *   The scope ids; Headscale's `openid profile email` are none of them.
   */
  private function tokenAccount(UserInterface $user, array $scopes): TokenAuthUser {
    $name = 'client-' . count($scopes);
    $consumer = Consumer::create(['client_id' => $name, 'label' => $name]);
    $consumer->save();
    $token = Oauth2Token::create([
      'bundle' => 'access_token',
      'auth_user_id' => $user->id(),
      'client' => $consumer->id(),
      'scopes' => $scopes,
      'value' => $name,
      'expire' => time() + 300,
      'status' => TRUE,
    ]);
    $token->save();
    return new TokenAuthUser(
      $this->container->get('permission_checker'),
      $token,
      $this->container->get('psr7.http_message_factory'),
      $this->container->get('request_stack'),
    );
  }

  /**
   * Reads the sync data as an account.
   *
   * @return array<string, mixed>
   *   The answer's attributes.
   */
  private function sync(AccountInterface $account, ?string $workspace = NULL): array {
    $this->container->get(MachineVisibilityInterface::class)->reset();
    $object = $this->post(VpnSyncResource::class, $account, $workspace === NULL ? [] : ['workspace' => $workspace]);
    $answer = [];
    foreach (['login_server', 'machines', 'members'] as $field) {
      $answer[$field] = $object->getField($field);
    }
    return $answer;
  }

  /**
   * Asks to join, as the runner of an account.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   * @param string $conductor_id
   *   The runner's id.
   * @param array<string, string> $more
   *   Further request attributes.
   */
  private function join(AccountInterface $account, string $conductor_id, array $more = []): void {
    $this->post(VpnJoinResource::class, $account, $more + ['conductor_id' => $conductor_id, 'login_id' => self::LOGIN]);
  }

  /**
   * Posts attributes to a resource.
   *
   * @param class-string<\Drupal\bb_preview\Resource\VpnSyncResource|\Drupal\bb_preview\Resource\VpnJoinResource> $class
   *   The resource class.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   * @param array<string, string> $attributes
   *   The request attributes.
   */
  private function post(string $class, AccountInterface $account, array $attributes): ResourceObject {
    $this->container->get('current_user')->setAccount($account);
    $resource = $class::create($this->container);
    $resource->setResourceResponseFactory($this->container->get('jsonapi_resources.resource_response_factory'));
    $resource->setDocumentExtractor($this->container->get('jsonapi_resources.document_extractor'));
    $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/vnd.api+json'], (string) json_encode(['data' => ['attributes' => $attributes]]));
    $object = $resource->process($request)->getResponseData()->getData()->getIterator()->current();
    self::assertInstanceOf(ResourceObject::class, $object);
    return $object;
  }

}
