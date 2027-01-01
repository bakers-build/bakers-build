<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\bb_core\Access\MachineVisibilityInterface;
use Drupal\bb_core\Conductor\ConductorRegistrar;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Registrar machine upsert and workspace resolution (BB-353 D5/D6).
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class MachineRegistrarTest extends KernelTestBase {

  use OgScopeFixtureTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og',
    'link', 'text', 'filter', 'bb_core',
    // Service accounts.
    'serialization', 'consumers', 'simple_oauth', 'bb_api_key',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_workspace', 'bb_team', 'bb_machine',
      'bb_group', 'bb_project', 'bb_conductor', 'bb_ticket',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['user']);
    $this->installOgScopeFixture();
    $this->createUser('uid1-dummy');
  }

  /**
   * Heartbeat with conductor_id + host_key creates and links a machine.
   */
  public function testHeartbeatCreatesMachineAndLinksConductor(): void {
    $this->seedProjectChain('proj-a');
    $owner = $this->createUser('owner');
    $conductor = $this->registrar()->heartbeat($owner, [
      'conductor_id' => 'uid-host-proj-a',
      'host_key' => '645ab895-b76a-5ada-8177-739c5b8ac740',
      'project' => 'proj-a',
      'max_parallel' => 2,
      'current_load' => 1,
    ]);

    $machine = $conductor->getMachine();
    $this->assertInstanceOf(BbMachineInterface::class, $machine);
    $this->assertSame('645ab895-b76a-5ada-8177-739c5b8ac740', $machine->getHostKey());
    $this->assertSame((int) $owner->id(), (int) $machine->get('owner_user_id')->target_id);
    // The budget is a backend setting: a legacy attribute is ignored.
    $this->assertSame(5, $machine->getMaxParallel());
    $this->assertSame(1, $machine->getCurrentLoad());
    $this->assertFalse($conductor->hasField('max_parallel'));
  }

  /**
   * A second owner sharing a host_key never changes the first owner's address.
   */
  public function testConnectionUrlStaysWithItsOwner(): void {
    $this->seedProjectChain('shared-host-project');
    $registrar = $this->registrar();
    $first = $this->createUser('shared-host-first');
    $second = $this->createUser('shared-host-second');
    $host = ['host_key' => 'shared-host', 'project' => 'shared-host-project'];
    $first_attrs = $host + ['conductor_id' => 'shared-first', 'connection_url' => 'ssh://first@host:22'];
    $second_attrs = $host + ['conductor_id' => 'shared-second', 'connection_url' => 'https://second.example'];
    $mine = $registrar->heartbeat($first, $first_attrs)->getMachine();
    $this->assertInstanceOf(BbMachineInterface::class, $mine);
    $theirs = $registrar->heartbeat($second, $second_attrs)->getMachine();
    $this->assertInstanceOf(BbMachineInterface::class, $theirs);
    $this->assertNotSame($mine->id(), $theirs->id());
    $registrar->heartbeat($second, ['connection_url' => NULL] + $second_attrs);
    $reloaded = $this->container->get('entity_type.manager')->getStorage('bb_machine')->loadUnchanged($mine->id());
    $this->assertInstanceOf(BbMachineInterface::class, $reloaded);
    $this->assertSame('ssh://first@host:22', $reloaded->get('connection_url')->value);
  }

  /**
   * Missing preserves, a valid address replaces, null clears, unsafe is 422.
   */
  public function testConnectionUrlRegistration(): void {
    $this->seedProjectChain('connection-project');
    $owner = $this->createUser('connection-owner');
    $attrs = [
      'conductor_id' => 'connection-conductor',
      'host_key' => 'connection-host',
      'project' => 'connection-project',
    ];
    $registrar = $this->registrar();
    $machine = $registrar->heartbeat($owner, $attrs + ['connection_url' => 'ssh://user@host:22'])->getMachine();
    $this->assertSame('ssh://user@host:22', $machine->get('connection_url')->value);
    $machine = $registrar->heartbeat($owner, $attrs)->getMachine();
    $this->assertSame('ssh://user@host:22', $machine->get('connection_url')->value);
    $machine = $registrar->heartbeat($owner, $attrs + ['connection_url' => 'https://host/path'])->getMachine();
    $this->assertSame('https://host/path', $machine->get('connection_url')->value);
    try {
      $registrar->heartbeat($owner, $attrs + ['connection_url' => 'javascript:alert(1)']);
      $this->fail('Unsafe URL accepted.');
    }
    catch (UnprocessableEntityHttpException $exception) {
      $this->assertSame(422, $exception->getStatusCode());
    }
    $this->assertSame('https://host/path', $registrar->heartbeat($owner, $attrs)->getMachine()->get('connection_url')->value);
    $this->assertNull($registrar->heartbeat($owner, $attrs + ['connection_url' => NULL])->getMachine()->get('connection_url')->value);
    $this->assertNull($registrar->heartbeat($owner, $attrs)->getMachine()->get('connection_url')->value);
  }

  /**
   * What a registration does to the two stored parts of the address.
   *
   * @param array<string, mixed> $attrs
   *   The address attributes of the registration.
   * @param string|null $direct
   *   The direct address afterwards.
   * @param bool $joined
   *   Whether the machine is in the private network afterwards.
   */
  #[DataProvider('addressReports')]
  public function testAddressReport(array $attrs, ?string $direct, bool $joined): void {
    $this->seedProjectChain('address-project');
    $owner = $this->createUser('address-owner');
    $base = ['conductor_id' => 'address-runner', 'host_key' => 'Box-1', 'project' => 'address-project'];
    $registrar = $this->registrar();
    $registrar->heartbeat($owner, $base + ['connection_url' => 'https://old.example', 'vpn_joined' => TRUE]);
    $machine = $registrar->heartbeat($owner, $base + $attrs)->getMachine();
    $this->assertInstanceOf(BbMachineInterface::class, $machine);
    $machine = $this->container->get('entity_type.manager')->getStorage('bb_machine')->loadUnchanged($machine->id());
    $this->assertInstanceOf(BbMachineInterface::class, $machine);
    $this->assertSame($direct, $machine->get('direct_url')->value);
    $this->assertSame($joined, (bool) $machine->get('vpn_joined')->value);
  }

  /**
   * Reports to a machine with a direct address that is in the network.
   *
   * @return array<string, array{array<string, mixed>, string|null, bool}>
   *   The attributes, the direct address and the network state afterwards.
   */
  public static function addressReports(): array {
    $old = 'https://old.example';
    return [
      'nothing' => [[], $old, TRUE],
      'left' => [['vpn_joined' => FALSE], $old, FALSE],
      'joined' => [['vpn_joined' => TRUE], $old, TRUE],
      'no boolean' => [['vpn_joined' => 'no'], $old, TRUE],
      'own address' => [['connection_url' => 'ssh://coder@BB-box-1:22'], NULL, TRUE],
      'own address, but left' => [['connection_url' => 'ssh://coder@bb-box-1', 'vpn_joined' => FALSE], NULL, FALSE],
      'other address' => [['connection_url' => 'ssh://u@host'], 'ssh://u@host', TRUE],
      'other address and left' => [['connection_url' => 'ssh://u@host', 'vpn_joined' => FALSE], 'ssh://u@host', FALSE],
      'own host, other port' => [['connection_url' => 'ssh://u@bb-box-1:2222'], 'ssh://u@bb-box-1:2222', TRUE],
      'null' => [['connection_url' => NULL], NULL, FALSE],
      'null, but joined' => [['connection_url' => NULL, 'vpn_joined' => TRUE], NULL, TRUE],
    ];
  }

  /**
   * Capacity is never stored on the conductor entity.
   */
  public function testCapacityNotWrittenOnConductor(): void {
    $this->seedProjectChain('proj-cap');
    $owner = $this->createUser('owner-cap');
    $conductor = $this->registrar()->heartbeat($owner, [
      'conductor_id' => 'cap-1',
      'host_key' => '0289a3e3-5766-57c0-a359-820c240bf0c8',
      'project' => 'proj-cap',
      'max_parallel' => 9,
      'current_load' => 4,
    ]);
    $this->assertFalse($conductor->hasField('max_parallel'));
    $this->assertFalse($conductor->hasField('current_load'));
    $this->assertSame(4, (int) $conductor->get('reported_load')->value);
    $this->assertSame(5, $conductor->getMachine()?->getMaxParallel());
  }

  /**
   * Unresolvable workspace fails registration with 422.
   */
  public function testUnresolvableWorkspaceIsRejected(): void {
    $project = $this->container->get('entity_type.manager')->getStorage('bb_project')
      ->create(['name' => 'orphan-project']);
    $project->save();

    $this->expectException(UnprocessableEntityHttpException::class);
    $this->registrar()->heartbeat($this->createUser('owner-orphan'), [
      'conductor_id' => 'orphan-mid',
      'host_key' => 'f4799fa5-9687-54eb-992b-eeca667d4c5a',
      'project' => 'orphan-project',
    ]);
  }

  /**
   * Explicit workspace attribute wins over project chain.
   */
  public function testExplicitWorkspaceAttribute(): void {
    $this->seedProjectChain('proj-explicit');
    $workspaces = $this->container->get('entity_type.manager')->getStorage('bb_workspace')
      ->loadByProperties(['name' => 'ws-proj-explicit']);
    $own = reset($workspaces);
    $this->assertNotFalse($own);

    $owner = $this->createUser('owner-explicit');
    $conductor = $this->registrar()->heartbeat($owner, [
      'conductor_id' => 'explicit-mid',
      'host_key' => 'dcc6761d-b670-5a15-a42f-84ece51643a4',
      'project' => 'proj-explicit',
      'workspace' => $own->uuid(),
    ]);
    $machine = $conductor->getMachine();
    $this->assertInstanceOf(BbMachineInterface::class, $machine);
    $this->assertFalse($machine->hasField('workspace_id'));
  }

  /**
   * Owner-saved host budget survives conflicting local heartbeat values.
   */
  public function testOwnerBudgetSurvivesConflictingConductorHeartbeats(): void {
    $this->seedProjectChain('proj-budget');
    $owner = $this->createUser('owner-budget');
    $first = $this->registrar()->heartbeat($owner, [
      'conductor_id' => 'budget-a',
      'host_key' => '4c6ed82f-e38a-52e2-845c-0470de2a88cd',
      'project' => 'proj-budget',
      'max_parallel' => 2,
    ]);
    $machine = $first->getMachine();
    $this->assertInstanceOf(BbMachineInterface::class, $machine);
    $machine->setMaxParallel(7);
    $machine->save();

    $this->registrar()->heartbeat($owner, [
      'conductor_id' => 'budget-a',
      'host_key' => '4c6ed82f-e38a-52e2-845c-0470de2a88cd',
      'project' => 'proj-budget',
      'max_parallel' => 3,
    ]);
    $this->registrar()->heartbeat($owner, [
      'conductor_id' => 'budget-b',
      'host_key' => '4c6ed82f-e38a-52e2-845c-0470de2a88cd',
      'project' => 'proj-budget',
      // A second conductor of one machine and project is another variant.
      'conductor_name' => 'shop',
      'max_parallel' => 9,
    ]);

    $fresh = $this->container->get('entity_type.manager')
      ->getStorage('bb_machine')->load($machine->id());
    $this->assertInstanceOf(BbMachineInterface::class, $fresh);
    $this->assertSame(7, $fresh->getMaxParallel());
  }

  /**
   * A new machine takes the runner's user; nothing reported later changes it.
   */
  #[TestWith([FALSE], 'person')]
  #[TestWith([TRUE], 'service account')]
  public function testNewMachineTakesReportedSshUser(bool $service_account): void {
    $this->seedProjectChain('proj-ssh');
    $workspaces = $this->container->get('entity_type.manager')->getStorage('bb_workspace')
      ->loadByProperties(['name' => 'ws-proj-ssh']);
    $owner = $this->createUser('owner-ssh', $service_account ? ['bb_service_workspace' => reset($workspaces)] : []);
    $attrs = ['conductor_id' => 'ssh-a', 'host_key' => 'ssh-host', 'project' => 'proj-ssh'];
    $second = ['conductor_id' => 'ssh-b', 'conductor_name' => 'shop'] + $attrs;
    $machine = $this->registrar()->heartbeat($owner, $attrs + ['ssh_user' => 'coder'])->getMachine();
    $this->assertInstanceOf(BbMachineInterface::class, $machine);
    $this->assertSame('coder', $this->reloaded($machine)->getSshUser());
    $visibility = $this->container->get(MachineVisibilityInterface::class);
    $this->assertSame($service_account, $visibility->mayJoinNetwork($machine));

    $this->registrar()->heartbeat($owner, $attrs + ['ssh_user' => 'other']);
    $this->registrar()->heartbeat($owner, $second + ['ssh_user' => 'other']);
    $this->assertSame('coder', $this->reloaded($machine)->getSshUser());

    $this->reloaded($machine)->set('ssh_user', 'chosen')->save();
    $this->registrar()->heartbeat($owner, $attrs + ['ssh_user' => 'coder']);
    $this->assertSame('chosen', $this->reloaded($machine)->getSshUser());

    $this->reloaded($machine)->set('owner_user_id', $this->createUser('next-ssh')->id())->save();
    $this->assertSame('bakers', $this->reloaded($machine)->getSshUser());
  }

  /**
   * Without a usable user the machine gets bakers, and registration succeeds.
   *
   * @param array<string, mixed> $reported
   *   What the runner reports.
   */
  #[TestWith([[]], 'older runner')]
  #[TestWith([['ssh_user' => 'root']], 'root')]
  #[TestWith([['ssh_user' => 'Root']], 'Root')]
  #[TestWith([['ssh_user' => 'a b']], 'invalid name')]
  #[TestWith([['ssh_user' => '']], 'empty')]
  #[TestWith([['ssh_user' => ['coder']]], 'array')]
  public function testUnusableSshUserFallsBackToBakers(array $reported): void {
    $this->seedProjectChain('proj-ssh');
    $machine = $this->registrar()->heartbeat($this->createUser('owner-ssh'), $reported + [
      'conductor_id' => 'ssh-a',
      'host_key' => 'ssh-host',
      'project' => 'proj-ssh',
    ])->getMachine();
    $this->assertInstanceOf(BbMachineInterface::class, $machine);
    $this->assertSame('bakers', $this->reloaded($machine)->get('ssh_user')->value);
  }

  /**
   * A heartbeat that loaded its rows before they were disabled enables nothing.
   */
  public function testHeartbeatNeverEnables(): void {
    $this->seedProjectChain('proj-off');
    $owner = $this->createUser('owner-off');
    $attrs = ['conductor_id' => 'off-a', 'host_key' => 'off-host', 'project' => 'proj-off'];
    $conductor = $this->registrar()->heartbeat($owner, $attrs);
    $machine = $conductor->getMachine();
    $this->assertInstanceOf(BbMachineInterface::class, $machine);
    $active = function (string $type, int|string $id): bool {
      return (bool) $this->container->get('database')->select($type, 't')->fields('t', ['active'])->condition('id', $id)->execute()->fetchField();
    };

    // Written behind the loaded entities, as another request does.
    foreach (['bb_machine' => $machine, 'bb_conductor' => $conductor] as $type => $entity) {
      $this->container->get('entity_type.manager')->getStorage($type)->load($entity->id());
      $this->container->get('database')->update($type)->fields(['active' => 0])->condition('id', $entity->id())->execute();
    }
    $again = $this->registrar()->heartbeat($owner, $attrs + ['current_load' => 2]);
    $this->assertSame('online', $again->getStatus());
    $this->assertFalse($active('bb_machine', $machine->id()));
    $this->assertFalse($active('bb_conductor', $conductor->id()));

    $later = $this->registrar()->heartbeat($owner, ['conductor_id' => 'off-b', 'conductor_name' => 'shop'] + $attrs);
    $this->assertFalse($active('bb_machine', $machine->id()));
    $this->assertFalse($later->isActive(), 'A runner registered later gets no work either.');

    $later->setPublished();
    $this->container->get('database')->update('bb_conductor')->fields(['active' => 0])->condition('id', $later->id())->execute();
    $this->registrar()->offline($later);
    $this->assertFalse($active('bb_conductor', $later->id()));
    $this->assertFalse($active('bb_machine', $machine->id()));
  }

  /**
   * Returns the machine as stored.
   */
  private function reloaded(BbMachineInterface $machine): BbMachineInterface {
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_machine')->loadUnchanged($machine->id());
    $this->assertInstanceOf(BbMachineInterface::class, $stored);
    return $stored;
  }

  /**
   * Returns the registrar service.
   */
  private function registrar(): ConductorRegistrar {
    return $this->container->get('bb_core.conductor_registrar');
  }

  /**
   * Seeds workspace → group → project for a project name.
   */
  private function seedProjectChain(string $project_name): void {
    $workspace = $this->container->get('entity_type.manager')->getStorage('bb_workspace')
      ->create(['name' => 'ws-' . $project_name]);
    $workspace->save();
    $group = $this->container->get('entity_type.manager')->getStorage('bb_group')
      ->create(['name' => 'g-' . $project_name, 'workspace_id' => $workspace->id()]);
    $group->save();
    $team = $this->container->get('entity_type.manager')->getStorage('bb_team')
      ->create(['name' => 't-' . $project_name, 'workspace_id' => $workspace->id()]);
    $team->save();
    $project = $this->container->get('entity_type.manager')->getStorage('bb_project')
      ->create(['name' => $project_name, 'group_id' => $group->id(), 'teams' => [$team->id()]]);
    $project->save();
  }

  /**
   * Creates a Drupal user.
   *
   * @param string $name
   *   The account name.
   * @param array<string, mixed> $values
   *   Further field values.
   */
  private function createUser(string $name, array $values = []): UserInterface {
    $user = $this->container->get('entity_type.manager')->getStorage('user')
      ->create(['name' => $name, 'status' => 1] + $values);
    $this->assertInstanceOf(UserInterface::class, $user);
    $user->save();
    $this->addContributorEverywhere($user);
    return $user;
  }

}
