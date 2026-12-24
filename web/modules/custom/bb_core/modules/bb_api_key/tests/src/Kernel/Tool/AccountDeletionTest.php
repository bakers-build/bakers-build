<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel\Tool;

use Drupal\Core\Entity\ContentEntityStorageInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Session\UserSessionRepositoryInterface;
use Drupal\bb_api_key\Form\ServiceAccountDeleteForm;
use Drupal\bb_core\Account\AccountCleanupException;
use Drupal\bb_core\Account\AccountDeletion;
use Drupal\bb_core\Account\UnknownUser;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Form\PersonDeleteForm;
use Drupal\consumers\Entity\ConsumerInterface;
use Drupal\user\AccountCancellation;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserDataInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * People and service accounts are deleted by the same rules.
 */
#[Group('bb_core')]
#[Group('bb_api_key')]
#[RunTestsInSeparateProcesses]
final class AccountDeletionTest extends ProvisionerToolTestBase {

  /**
   * The site administrator.
   */
  private UserInterface $admin;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_machine');
    Role::create(['id' => 'site_admin', 'label' => 'Site admin'])->grantPermission('administer users')->save();
    $this->admin = $this->account('site-admin', ['site_admin']);
    $this->setCurrentUser($this->admin);
  }

  /**
   * Both kinds of account.
   *
   * @return array<string, array{string}>
   *   The kinds.
   */
  public static function kinds(): array {
    return ['person' => ['person'], 'service account' => ['service account']];
  }

  /**
   * Access ends, the row goes and what the account wrote keeps an author.
   */
  #[DataProvider('kinds')]
  public function testEndsAccessAndKeepsAuthorship(string $kind): void {
    $user = $this->accountOf($kind);
    $uid = (int) $user->id();
    $ticket = $this->ticket('T-1', ['owner_user_id' => $uid]);
    $client = $this->storage('consumer')->create([
      'client_id' => 'shared',
      'label' => 'Shared',
      'owner_id' => $this->admin->id(),
      'user_id' => $uid,
    ]);
    $client->save();
    // Blocking alone already drops access tokens, not refresh tokens.
    foreach (['access_token', 'refresh_token'] as $bundle) {
      $this->storage('oauth2_token')->create([
        'bundle' => $bundle,
        'auth_user_id' => $uid,
        'client' => $client->id(),
        'value' => 'sign-in-' . $bundle,
        'expire' => $this->container->get('datetime.time')->getRequestTime() + 300,
      ])->save();
    }
    self::assertNotSame([], $this->manager()->managedConsumers($user));

    $this->deletion()->delete($user, $this->admin);

    self::assertNull($this->storage('user')->loadUnchanged($uid));
    self::assertSame([], $this->manager()->managedConsumers($user));
    self::assertSame([], $this->storage('oauth2_token')->loadMultiple());
    self::assertSame([], $this->storage('og_membership')->loadByProperties(['uid' => $uid]));
    $unknown = (int) $this->container->get(UnknownUser::class)->ensure()->id();
    self::assertSame($unknown, (int) $this->reload($ticket)->get('owner_user_id')->target_id);
    $kept = $this->storage('consumer')->loadUnchanged($client->id());
    self::assertInstanceOf(ConsumerInterface::class, $kept, 'a client an operator set up stays');
    self::assertTrue($kept->get('user_id')->isEmpty(), 'it acts as nobody');
  }

  /**
   * An online runner or an active run refuses, names the machine, keeps all.
   */
  #[DataProvider('kinds')]
  public function testRefusesWhileMachineIsInUse(string $kind): void {
    $user = $this->accountOf($kind);
    $runner = $this->runner($this->machine('build box', $user), 'online');
    $ticket = $this->ticket('T-1', ['assignee_user_id' => $user->id()]);

    $this->assertRefused($user, $this->admin, 'build box');

    $runner->set('status', 'offline')->save();
    $this->activeRun($ticket, $runner);
    $this->assertRefused($user, $this->admin, 'build box');
    self::assertSame((int) $user->id(), (int) $this->reload($ticket)->get('assignee_user_id')->target_id);
  }

  /**
   * Open tickets lose it and are not refilled; its content keeps an author.
   */
  #[DataProvider('kinds')]
  public function testClearsOpenTickets(string $kind): void {
    $user = $this->accountOf($kind);
    $uid = $user->id();
    $runner = $this->runner($this->machine('idle box', $user), 'offline');
    $open = $this->ticket('T-1', [
      'owner_user_id' => $uid,
      'assignee_user_id' => $uid,
      'reviewers' => [$uid, $this->lead->id()],
      'conductor_id' => $runner->id(),
    ]);
    $closed = $this->ticket('T-2', ['assignee_user_id' => $uid, 'state' => 'done']);

    $this->deletion()->delete($user, $this->admin);

    $this->reload($open)->set('title', 'Saved again')->save();
    $open = $this->reload($open);
    self::assertTrue($open->get('assignee_user_id')->isEmpty());
    self::assertTrue($open->get('conductor_id')->isEmpty());
    self::assertSame([(int) $this->lead->id()], array_map('intval', array_column($open->get('reviewers')->getValue(), 'target_id')));
    $unknown = (int) $this->container->get(UnknownUser::class)->ensure()->id();
    self::assertSame($unknown, (int) $open->get('owner_user_id')->target_id);
    self::assertSame($unknown, (int) $this->reload($closed)->get('assignee_user_id')->target_id);
  }

  /**
   * An idle machine goes; one with runs is disabled and stays, like its team.
   */
  #[DataProvider('kinds')]
  public function testDeletesIdleMachineAndDisablesMachineWithHistory(string $kind): void {
    $user = $this->accountOf($kind);
    $idle = $this->machine('idle box', $user);
    $idleRunner = $this->runner($idle, 'offline');
    $used = $this->machine('used box', $user);
    $usedRunner = $this->runner($used, 'offline');
    $this->activeRun($this->ticket('T-1'), $usedRunner)->set('state', 'done')->save();
    $this->setCurrentUser($user);
    $team = $this->team('Own crew', $user);
    $this->setCurrentUser($this->admin);

    $this->deletion()->delete($user, $this->admin);

    self::assertNull($this->storage('bb_machine')->loadUnchanged($idle->id()));
    self::assertNull($this->storage('bb_conductor')->loadUnchanged($idleRunner->id()));
    self::assertNotNull($this->storage('bb_machine')->loadUnchanged($used->id()));
    $kept = $this->storage('bb_conductor')->loadUnchanged($usedRunner->id());
    self::assertInstanceOf(BbConductorInterface::class, $kept);
    self::assertFalse((bool) $kept->get('active')->value);
    self::assertSame('Unknown user', (string) $kept->get('owner_user_id')->entity?->label());
    self::assertNotNull($this->storage('bb_team')->loadUnchanged($team->id()));
  }

  /**
   * A delete that fails midway leaves a blocked account; a retry finishes.
   */
  #[DataProvider('kinds')]
  public function testFailureStaysBlockedAndRetryFinishes(string $kind): void {
    $user = $this->accountOf($kind);
    $sessions = $this->createMock(UserSessionRepositoryInterface::class);
    $sessions->method('deleteAll')->willThrowException(new \RuntimeException('Session store unavailable.'));
    $failing = new AccountDeletion(
      $this->container->get('entity_type.manager'),
      $this->container->get('database'),
      $this->container->get('lock'),
      $sessions,
      $this->container->get('bb_core.machine_removal_guard'),
      $this->container->get('bb_core.membership_writer'),
      $this->container->get(UnknownUser::class),
    );

    $failed = FALSE;
    try {
      $failing->delete($user, $this->admin);
    }
    catch (AccountCleanupException) {
      $failed = TRUE;
    }
    self::assertTrue($failed);
    $stored = $this->stored($user);
    self::assertTrue($stored->isBlocked());

    $this->deletion()->delete($stored, $this->admin);
    self::assertNull($this->storage('user')->loadUnchanged($user->id()));
  }

  /**
   * A failure at the last step undoes the move to the unknown user.
   */
  #[DataProvider('kinds')]
  public function testFailureAtTheLastStepRollsBackAndRetryFinishes(string $kind): void {
    $user = $this->accountOf($kind);
    $uid = (int) $user->id();
    $ticket = $this->ticket('T-1', ['owner_user_id' => $uid]);
    // Core clears the user's data after it deleted the row.
    $userData = $this->container->get('user.data');
    $failing = $this->createMock(UserDataInterface::class);
    $failing->method('delete')->willThrowException(new \RuntimeException('User data unavailable.'));
    $this->container->set('user.data', $failing);
    $failed = FALSE;
    try {
      $this->deletion()->delete($user, $this->admin);
    }
    catch (AccountCleanupException) {
      $failed = TRUE;
    }
    $this->container->set('user.data', $userData);

    self::assertTrue($failed);
    $stored = $this->stored($user);
    self::assertTrue($stored->isBlocked());
    self::assertSame($uid, (int) $this->reload($ticket)->get('owner_user_id')->target_id);

    $this->deletion()->delete($stored, $this->admin);
    self::assertNull($this->storage('user')->loadUnchanged($uid));
    self::assertSame('Unknown user', (string) $this->reload($ticket)->get('owner_user_id')->entity?->label());
  }

  /**
   * A shared private network loses its sync account and asks for another.
   */
  public function testReleasesTheSyncAccountOfPrivateNetwork(): void {
    $bot = $this->accountOf('service account');
    $this->workspace->set('vpn_sync_account', $bot->id())->save();
    self::assertStringContainsString('private network of ' . $this->workspace->label(), $this->confirmation($bot)['attention']);

    $this->deletion()->delete($bot, $this->admin);

    $workspace = $this->storage('bb_workspace')->loadUnchanged($this->workspace->id());
    self::assertInstanceOf(BbWorkspaceInterface::class, $workspace);
    self::assertTrue($workspace->get('vpn_sync_account')->isEmpty());
  }

  /**
   * A workspace keeps its owner and its last admin; the refusal names it.
   */
  public function testRefusesWorkspaceOwnerAndLastAdmin(): void {
    $owner = $this->accountOf('person');
    $this->storage('bb_workspace')->create([
      'name' => 'Owned Bakery',
      'slug' => 'owned',
      'owner_user_id' => $owner->id(),
    ])->save();
    $this->assertRefused($owner, $this->admin, 'Owned Bakery');

    $chief = $this->account('chief');
    $led = $this->storage('bb_workspace')->create(['name' => 'Led Bakery', 'slug' => 'led']);
    $led->save();
    $seats = ['entity_type' => 'bb_workspace', 'entity_id' => $led->id()];
    foreach ($this->storage('og_membership')->loadByProperties($seats) as $seat) {
      $seat->delete();
    }
    $this->addMembership($led, $chief, ['lead']);
    $this->assertRefused($chief, $this->admin, 'Led Bakery');

    $second = $this->account('second-chief');
    $this->addMembership($led, $second, ['lead']);
    $second->block()->save();
    $this->assertRefused($chief, $this->admin, 'Led Bakery');

    $second->activate()->save();
    $this->deletion()->delete($chief, $this->admin);
    self::assertNull($this->storage('user')->loadUnchanged($chief->id()));
  }

  /**
   * The first account, the own one, anonymous and the stand-in stay.
   */
  public function testProtectsAccountsTheSiteNeeds(): void {
    $root = User::load(1);
    $anonymous = User::getAnonymousUser();
    $unknown = $this->container->get(UnknownUser::class)->ensure();
    self::assertInstanceOf(UserInterface::class, $root);
    foreach (['first' => $root, 'own' => $this->admin, 'anonymous' => $anonymous, 'unknown' => $unknown] as $which => $user) {
      self::assertNotNull($this->deletion()->refusal($user, $this->admin), $which);
      self::assertFalse($user->access('delete', $this->admin), $which);
    }
    self::assertFalse($root->access('delete', $root));
  }

  /**
   * Only `administer users` deletes a person; service accounts have their list.
   */
  public function testOnlySiteAdministratorDeletesPerson(): void {
    $person = $this->accountOf('person');
    self::assertTrue($person->access('delete', $this->admin));
    foreach ([$this->lead, $this->actor, $person, new AnonymousUserSession()] as $account) {
      self::assertFalse($person->access('delete', $account), $account->getAccountName());
    }
    self::assertFalse($this->accountOf('service account')->access('delete', $this->admin));
  }

  /**
   * No other path removes a user row; blocking stays.
   */
  public function testNoWayAroundTheService(): void {
    self::assertSame(['user_cancel_block', 'user_cancel_block_unpublish'], $this->cancelMethods());

    $person = $this->accountOf('person');
    foreach (['person' => $person, 'service account' => $this->accountOf('service account')] as $kind => $user) {
      $refused = FALSE;
      try {
        $user->delete();
      }
      catch (EntityStorageException) {
        $refused = TRUE;
      }
      self::assertTrue($refused, $kind);
      self::assertTrue($this->stored($user)->isActive(), $kind);
    }
    $this->stored($person)->block()->save();
    self::assertTrue($this->stored($person)->isBlocked());
  }

  /**
   * The confirmation names person, workspaces, effects and billed worklogs.
   */
  public function testConfirmationNamesWhatGoes(): void {
    $person = $this->accountOf('person');
    $this->ticket('T-1', ['owner_user_id' => $person->id(), 'assignee_user_id' => $person->id()]);

    $form = PersonDeleteForm::create($this->container);
    $built = $form->buildForm([], new FormState(), $person);

    self::assertStringContainsString('person', (string) $form->getQuestion());
    self::assertStringContainsString('cannot be undone', (string) $form->getDescription());
    self::assertNotFalse($built['actions']['submit']['#access'] ?? TRUE);
    $lines = $this->confirmation($person);
    foreach (['tool-workspace', '1 open ticket'] as $text) {
      self::assertStringContainsString($text, $lines['neutral']);
    }
    foreach (['"Unknown user" as author: 1 ticket', 'Billed worklogs lose'] as $text) {
      self::assertStringContainsString($text, $lines['attention']);
    }

    $this->runner($this->machine('build box', $person), 'online');
    $built = $form->buildForm([], new FormState(), $person);
    self::assertFalse($built['actions']['submit']['#access']);
    self::assertArrayNotHasKey('attention', $built['consequences']);
    self::assertArrayNotHasKey('neutral', $built['consequences']);
  }

  /**
   * A private project is announced: only a site administrator opens it later.
   */
  #[DataProvider('kinds')]
  public function testConfirmationWarnsAboutPrivateProjects(string $kind): void {
    $user = $this->accountOf($kind);
    $this->project('TEAM', $this->foreignTeam)->set('owner_user_id', $user->id())->save();
    self::assertStringNotContainsString('private project', $this->confirmation($user)['attention']);

    $project = $this->project('OWN', NULL)->set('owner_user_id', $user->id());
    $project->save();
    self::assertStringContainsString('1 private project stays, but only the site administrator can open it', $this->confirmation($user)['attention']);

    $this->deletion()->delete($user, $this->admin);
    $kept = $this->storage('bb_project')->loadUnchanged($project->id());
    self::assertNotNull($kept);
    self::assertFalse($kept->access('view', $this->lead));
  }

  /**
   * The confirmation's sentences, joined per note.
   *
   * @return array<string, string>
   *   Text keyed by the note's tone.
   */
  private function confirmation(UserInterface $user): array {
    $class = $this->manager()->isServiceAccount($user) ? ServiceAccountDeleteForm::class : PersonDeleteForm::class;
    $built = $class::create($this->container)->buildForm([], new FormState(), $user);
    return array_map(
      static fn (array $note): string => implode("\n", array_map('strval', $note['#slots']['body']['#items'])),
      array_intersect_key($built['consequences'], ['attention' => TRUE, 'neutral' => TRUE]),
    );
  }

  /**
   * The methods core offers to cancel an account.
   *
   * @return list<string>
   *   Method names, sorted.
   */
  private function cancelMethods(): array {
    $names = array_filter(array_keys($this->container->get(AccountCancellation::class)->cancelMethods()), static fn ($key): bool => str_starts_with((string) $key, 'user_cancel_'));
    sort($names);
    return $names;
  }

  /**
   * Asserts a refusal that contains the text and changes nothing.
   */
  private function assertRefused(UserInterface $user, AccountInterface $actor, string $text): void {
    $memberships = count($this->storage('og_membership')->loadByProperties(['uid' => $user->id()]));
    $message = '';
    try {
      $this->deletion()->delete($user, $actor);
    }
    catch (\InvalidArgumentException $error) {
      $message = $error->getMessage();
    }
    self::assertStringContainsString($text, $message);
    self::assertTrue($this->stored($user)->isActive());
    self::assertCount($memberships, $this->storage('og_membership')->loadByProperties(['uid' => $user->id()]));
  }

  /**
   * A workspace and team member of the kind, with an API key.
   */
  private function accountOf(string $kind): UserInterface {
    if ($kind === 'service account') {
      return $this->serviceAccount('Doomed Bot', $this->foreignTeam);
    }
    $person = $this->account('person');
    $this->addMembership($this->workspace, $person, ['contributor']);
    $this->addMembership($this->foreignTeam, $person);
    $current = $this->container->get('current_user')->getAccount();
    $this->setCurrentUser($person);
    $this->container->get('bb_api_key.manager')->create($person, 'ci', $this->container->get('datetime.time')->getCurrentTime() + 86400);
    $this->setCurrentUser($current);
    return $person;
  }

  /**
   * A machine of the account.
   */
  private function machine(string $name, UserInterface $owner): BbMachineInterface {
    $machine = $this->storage('bb_machine')->create([
      'name' => $name,
      'host_key' => str_replace(' ', '-', $name),
      'max_parallel' => 1,
      'owner_user_id' => $owner->id(),
    ]);
    self::assertInstanceOf(BbMachineInterface::class, $machine);
    $machine->save();
    return $machine;
  }

  /**
   * A runner of the machine's owner on the machine.
   */
  private function runner(BbMachineInterface $machine, string $status): BbConductorInterface {
    $runner = $this->storage('bb_conductor')->create([
      'conductor_id' => 'runner-' . $machine->id(),
      'label' => 'runner-' . $machine->id(),
      'owner_user_id' => $machine->get('owner_user_id')->target_id,
      'status' => $status,
      'project_id' => $this->project->id(),
      'states' => ['working'],
      'machine' => $machine->id(),
    ]);
    self::assertInstanceOf(BbConductorInterface::class, $runner);
    $runner->save();
    return $runner;
  }

  /**
   * A running run of the ticket on the runner.
   */
  private function activeRun(BbTicketInterface $ticket, BbConductorInterface $runner): BbRunInterface {
    $run = $this->storage('bb_run')->create([
      'ticket_id' => $ticket->id(),
      'conductor_id' => $runner->id(),
      'state' => 'running',
      'claim_expires_at' => $this->container->get('datetime.time')->getRequestTime() + 600,
      'state_at_start' => 'working',
    ]);
    self::assertInstanceOf(BbRunInterface::class, $run);
    $run->save();
    return $run;
  }

  /**
   * The account as stored.
   */
  private function stored(UserInterface $account): UserInterface {
    $user = $this->storage('user')->loadUnchanged($account->id());
    self::assertInstanceOf(UserInterface::class, $user);
    return $user;
  }

  /**
   * An entity storage.
   */
  private function storage(string $type): ContentEntityStorageInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage($type);
    self::assertInstanceOf(ContentEntityStorageInterface::class, $storage);
    return $storage;
  }

  /**
   * The service under test.
   */
  private function deletion(): AccountDeletion {
    return $this->container->get(AccountDeletion::class);
  }

}
