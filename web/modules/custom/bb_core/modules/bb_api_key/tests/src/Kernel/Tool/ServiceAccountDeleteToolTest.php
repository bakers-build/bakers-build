<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel\Tool;

use Drupal\Core\Entity\ContentEntityStorageInterface;
use Drupal\Core\Entity\EntityReferenceSelection\SelectionInterface;
use Drupal\bb_core\Account\UnknownUser;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\Tests\bb_core\Kernel\Tool\FullNameFieldTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A workspace administrator deletes a service account and what goes with it.
 */
#[Group('bb_api_key')]
#[RunTestsInSeparateProcesses]
final class ServiceAccountDeleteToolTest extends ProvisionerToolTestBase {

  use FullNameFieldTrait;

  /**
   * The account the tests delete.
   */
  private UserInterface $bot;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_machine');
    $this->bot = $this->serviceAccount('Doomed Bot', $this->foreignTeam);
    $this->setCurrentUser($this->lead);
  }

  /**
   * An administrator deletes active and disabled accounts; keys go with them.
   */
  public function testAdministratorDeletesActiveAndDisabledAccounts(): void {
    $disabled = $this->serviceAccount('Retired', $this->foreignTeam);
    $this->manager()->disable($disabled, $this->lead);
    self::assertNotSame([], $this->manager()->managedConsumers($this->bot));

    foreach ([$this->bot, $disabled] as $account) {
      $this->outputs($this->runTool('bakers_service_account_delete', ['account' => $account->uuid()]));
      self::assertNull($this->storage('user')->loadUnchanged($account->id()));
      self::assertSame([], $this->manager()->managedConsumers($account));
      self::assertSame([], $this->storage('og_membership')->loadByProperties(['uid' => $account->id()]));
    }
  }

  /**
   * A provisioner, a member and another workspace's administrator are refused.
   */
  public function testRefusesEveryoneElse(): void {
    $this->setCurrentUser($this->provisioner);
    $own = $this->userByUuid($this->outputs($this->runTool('bakers_service_account_create', [
      'team' => $this->ownTeam->uuid(),
      'name' => 'own-bot',
      'workspace_role' => 'guest',
      'team_role' => 'member',
    ]))['uuid']);
    $foreign = $this->account('foreign-lead');
    $this->addMembership($this->otherWorkspaceTeam()->get('workspace_id')->entity, $foreign, ['lead']);

    foreach ([$this->provisioner, $this->actor, $foreign] as $caller) {
      $this->setCurrentUser($caller);
      foreach ([$own, $this->bot] as $account) {
        self::assertFalse($this->runTool('bakers_service_account_delete', ['account' => $account->uuid()])->isSuccess(), $caller->getAccountName());
        self::assertTrue($this->storedUser($account)->isActive());
        self::assertNotSame([], $this->manager()->managedConsumers($account));
      }
    }
  }

  /**
   * An online runner or an active run refuses, names the machine, keeps all.
   */
  public function testRefusesWhileMachineIsInUse(): void {
    $machine = $this->machine('build box');
    $runner = $this->runner($machine, 'online');
    $ticket = $this->ticket('T-1', ['assignee_user_id' => $this->bot->id()]);
    $delete = ['account' => $this->bot->uuid()];

    $this->assertFailure($this->runTool('bakers_service_account_delete', $delete), 'build box');

    $runner->set('status', 'offline')->save();
    $this->activeRun($ticket, $runner);
    $this->assertFailure($this->runTool('bakers_service_account_delete', $delete), 'build box');

    self::assertTrue($this->storedUser($this->bot)->isActive());
    self::assertNotSame([], $this->manager()->managedConsumers($this->bot));
    self::assertSame((int) $this->bot->id(), (int) $this->reload($ticket)->get('assignee_user_id')->target_id);
  }

  /**
   * Open tickets lose it and are not refilled; its content keeps an author.
   */
  public function testClearsOpenTicketsAndKeepsAuthorship(): void {
    $runner = $this->runner($this->machine('idle box'), 'offline');
    $uid = $this->bot->id();
    $open = $this->ticket('T-1', [
      'owner_user_id' => $uid,
      'assignee_user_id' => $uid,
      'reviewers' => [$uid, $this->lead->id()],
      'conductor_id' => $runner->id(),
    ]);
    $closed = $this->ticket('T-2', ['assignee_user_id' => $uid, 'state' => 'done']);

    $this->outputs($this->runTool('bakers_service_account_delete', ['account' => $this->bot->uuid()]));

    $open = $this->reload($open);
    $open->set('title', 'Saved again')->save();
    $open = $this->reload($open);
    self::assertTrue($open->get('assignee_user_id')->isEmpty());
    self::assertTrue($open->get('conductor_id')->isEmpty());
    self::assertSame([(int) $this->lead->id()], array_map('intval', array_column($open->get('reviewers')->getValue(), 'target_id')));
    $unknown = $this->container->get(UnknownUser::class)->ensure();
    self::assertSame($unknown->id(), $open->get('owner_user_id')->target_id);
    self::assertSame((int) $unknown->id(), (int) $this->reload($closed)->get('assignee_user_id')->target_id);
  }

  /**
   * An idle machine goes; one with runs is disabled and stays, like its team.
   */
  public function testDeletesIdleMachineAndDisablesMachineWithHistory(): void {
    $idle = $this->machine('idle box');
    $idleRunner = $this->runner($idle, 'offline');
    $used = $this->machine('used box');
    $usedRunner = $this->runner($used, 'offline');
    $run = $this->activeRun($this->ticket('T-1'), $usedRunner);
    $run->set('state', 'done')->save();
    $this->setCurrentUser($this->bot);
    $team = $this->team('Bot crew', $this->bot);
    $this->setCurrentUser($this->lead);

    $this->outputs($this->runTool('bakers_service_account_delete', ['account' => $this->bot->uuid()]));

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
   * The people search finds an account by its typed name, never a deleted one.
   */
  public function testPeopleSearchAndPickers(): void {
    $this->installFullNameField();
    $this->storage('user')->resetCache();
    // Memoised per request; the setup joined the account after the lead read.
    $this->container->get('bb_core.workspace_read_scope')->reset();
    $names = fn (string $text): array => array_column($this->outputs($this->runTool('bakers_user_search', ['query' => $text]))['users'], 'uuid');
    $handler = $this->container->get('plugin.manager.entity_reference_selection')->getInstance([
      'target_type' => 'user',
      'handler' => 'bb_workspace_members',
      'bb_active_workspace' => $this->workspace->id(),
    ]);
    self::assertInstanceOf(SelectionInterface::class, $handler);
    $selection = static fn (string $text): array => array_merge([], ...array_map('array_values', array_values($handler->getReferenceableEntities($text))));
    self::assertSame([$this->bot->uuid()], $names('doomed bot'));
    self::assertSame(['Doomed Bot'], $selection('Doomed B'));

    $this->outputs($this->runTool('bakers_service_account_delete', ['account' => $this->bot->uuid()]));

    foreach (['Doomed', 'Unknown'] as $text) {
      self::assertSame([], $names($text));
      self::assertSame([], $selection($text));
    }
  }

  /**
   * A machine of the account.
   */
  private function machine(string $name): BbMachineInterface {
    $machine = $this->storage('bb_machine')->create([
      'name' => $name,
      'host_key' => str_replace(' ', '-', $name),
      'max_parallel' => 1,
      'owner_user_id' => $this->bot->id(),
    ]);
    self::assertInstanceOf(BbMachineInterface::class, $machine);
    $machine->save();
    return $machine;
  }

  /**
   * A runner of the account on the machine.
   */
  private function runner(BbMachineInterface $machine, string $status): BbConductorInterface {
    $runner = $this->storage('bb_conductor')->create([
      'conductor_id' => 'runner-' . $machine->id(),
      'label' => 'runner-' . $machine->id(),
      'owner_user_id' => $this->bot->id(),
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
  private function storedUser(UserInterface $account): UserInterface {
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

}
