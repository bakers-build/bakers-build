<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\bb_core\Conductor\ConductorRegistrar;
use Drupal\bb_core\Entity\BbConductor;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachine;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\bb_core\Form\BbEntityDetailCardForm;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers the machine and conductor `assignment` setting.
 *
 * The conductor's own value wins unless it defers to its machine.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ConductorAssignmentSettingTest extends KernelTestBase {

  use OgScopeFixtureTrait;

  private const HOST_KEY = '63655f9e-904a-5f43-92cc-c48a75ae7eae';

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
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_workspace', 'bb_team', 'bb_machine',
      'bb_group', 'bb_project', 'bb_conductor',
      'bb_ticket', 'bb_comment', 'bb_thread', 'bb_run', 'bb_term',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['user']);
    $this->installOgScopeFixture();
    $this->createUser('uid1-dummy');
    $this->createProject('default-project');
  }

  /**
   * New machines forbid; new conductors defer to their machine.
   */
  public function testDefaults(): void {
    $conductor = $this->heartbeat($this->createUser('owner'));
    $machine = $conductor->getMachine();
    $this->assertInstanceOf(BbMachineInterface::class, $machine);

    $this->assertSame('forbid', $machine->getAssignment());
    $this->assertSame('machine', $conductor->getAssignment());
    $this->assertSame(['value' => 'forbid', 'source' => 'machine'], $conductor->getEffectiveAssignment());
  }

  /**
   * The effective value for every conductor and machine pair.
   */
  #[DataProvider('precedenceProvider')]
  public function testPrecedence(string $conductor_value, string $machine_value, string $value, string $source): void {
    $conductor = $this->heartbeat($this->createUser('owner'));
    $conductor->getMachine()?->set('assignment', $machine_value)->save();
    $conductor->set('assignment', $conductor_value)->save();

    $this->assertSame(['value' => $value, 'source' => $source], $conductor->getEffectiveAssignment());
    // The display says "runner" for the runner's own setting.
    $this->assertSame("$value (" . str_replace('conductor', 'runner', $source) . ")", $conductor->get('assignment_effective')->value);
  }

  /**
   * Conductor value, machine value, effective value, source.
   *
   * @return array<string, list<string>>
   *   The six pairs.
   */
  public static function precedenceProvider(): array {
    return [
      'machine/allow' => ['machine', 'allow', 'allow', 'machine'],
      'machine/forbid' => ['machine', 'forbid', 'forbid', 'machine'],
      'allow/allow' => ['allow', 'allow', 'allow', 'conductor'],
      'allow/forbid' => ['allow', 'forbid', 'allow', 'conductor'],
      'forbid/allow' => ['forbid', 'allow', 'forbid', 'conductor'],
      'forbid/forbid' => ['forbid', 'forbid', 'forbid', 'conductor'],
    ];
  }

  /**
   * A conductor without a machine resolves to forbid from the machine.
   */
  public function testWithoutMachine(): void {
    $conductor = $this->heartbeat($this->createUser('owner'));
    $conductor->set('machine', NULL);

    $this->assertSame(['value' => 'forbid', 'source' => 'machine'], $conductor->getEffectiveAssignment());
  }

  /**
   * A heartbeat never writes the setting, so re-registration keeps it.
   */
  public function testReRegistrationKeepsAllow(): void {
    $owner = $this->createUser('owner');
    $conductor = $this->heartbeat($owner);
    $machine = $conductor->getMachine();
    $this->assertInstanceOf(BbMachineInterface::class, $machine);
    $machine->set('assignment', 'allow')->save();
    $conductor->set('assignment', 'allow')->save();

    $again = $this->heartbeat($owner, ['assignment' => 'forbid']);

    $this->container->get('entity_type.manager')->getStorage('bb_machine')->resetCache();
    $this->assertSame($conductor->id(), $again->id());
    $this->assertSame('allow', $again->getAssignment());
    $this->assertSame('allow', BbMachine::load($machine->id())?->getAssignment());
  }

  /**
   * Only the owner may edit either setting; the Settings forms offer both.
   *
   * The cards show them.
   */
  public function testOnlyTheOwnerMayEdit(): void {
    $owner = $this->createUser('owner');
    $peer = $this->createUser('peer');
    $conductor = $this->heartbeat($owner);
    $machine = $conductor->getMachine();
    $this->assertInstanceOf(BbMachineInterface::class, $machine);

    foreach ([$conductor, $machine] as $entity) {
      $this->assertTrue($entity->get('assignment')->access('edit', $owner), $entity->getEntityTypeId());
      $this->assertFalse($entity->get('assignment')->access('edit', $peer), $entity->getEntityTypeId());
    }
    $this->assertFalse($conductor->get('assignment_effective')->access('edit', $owner));

    $this->assertContains('assignment', BbEntityDetailCardForm::fields('bb_machine', 'identity')['show'] ?? []);
    $this->assertContains('assignment', BbEntityDetailCardForm::fields('bb_conductor', 'identity')['show'] ?? []);
    foreach ([$conductor, $machine] as $entity) {
      $this->installSettingsFormDisplay($entity->getEntityTypeId());
      $this->assertNotNull(EntityFormDisplay::collectRenderDisplay($entity, 'settings')->getComponent('assignment'), $entity->getEntityTypeId());
    }
    $this->assertContains('assignment_effective', BbEntityDetailCardForm::fields('bb_conductor', 'identity')['show'] ?? []);
  }

  /**
   * Only the owner may edit the private-network opt-in, admins included.
   */
  public function testNetworkOptInIsOwnerOnly(): void {
    $owner = $this->createUser('owner');
    $machine = $this->heartbeat($owner)->getMachine();
    $this->assertInstanceOf(BbMachineInterface::class, $machine);
    $manager = $this->container->get('entity_type.manager');
    $lead = $this->createUser('lead');
    foreach ($manager->getStorage('bb_workspace')->loadMultiple() as $workspace) {
      $this->addMembership($workspace, $lead, ['lead']);
    }
    $manager->getStorage('user_role')
      ->create(['id' => 'site_admin', 'label' => 'Admin', 'permissions' => ['administer bakers']])->save();
    $admin = $this->createUser('admin');
    $admin->addRole('site_admin')->save();

    $this->assertTrue($machine->get('vpn_opt_in')->access('edit', $owner));
    foreach ([$lead, $admin] as $account) {
      $this->assertFalse($machine->get('vpn_opt_in')->access('edit', $account), $account->getAccountName());
    }
    // Probe: the admin may write another field of this machine.
    $this->assertTrue($machine->get('max_parallel')->access('edit', $admin));
    $this->installSettingsFormDisplay('bb_machine');
    $this->assertNotNull(EntityFormDisplay::collectRenderDisplay($machine, 'settings')->getComponent('vpn_opt_in'));
  }

  /**
   * The update installs the opt-in; existing machines stay out of the network.
   */
  public function testNetworkOptInUpdate(): void {
    $machine_id = $this->heartbeat($this->createUser('owner'))->getMachine()?->id();
    $updates = $this->container->get('entity.definition_update_manager');
    $updates->uninstallFieldStorageDefinition($updates->getFieldStorageDefinition('vpn_opt_in', 'bb_machine'));

    $this->container->get('module_handler')->loadInclude('bb_core', 'install');
    bb_core_update_11010();

    $this->assertNotNull($updates->getFieldStorageDefinition('vpn_opt_in', 'bb_machine'));
    $this->container->get('entity_type.manager')->getStorage('bb_machine')->resetCache();
    $this->assertSame('0', (string) BbMachine::load($machine_id)?->get('vpn_opt_in')->value);
  }

  /**
   * The owner alone sets the SSH user of a person's machine.
   */
  public function testSshUserOfPersonsMachineIsOwnerOnly(): void {
    $owner = $this->createUser('owner');
    $machine = $this->heartbeat($owner)->getMachine();
    $this->assertInstanceOf(BbMachineInterface::class, $machine);
    $manager = $this->container->get('entity_type.manager');
    $lead = $this->createUser('lead');
    foreach ($manager->getStorage('bb_workspace')->loadMultiple() as $workspace) {
      $this->addMembership($workspace, $lead, ['lead']);
    }
    $manager->getStorage('user_role')
      ->create(['id' => 'site_admin', 'label' => 'Admin', 'permissions' => ['administer bakers']])->save();
    $admin = $this->createUser('admin');
    $admin->addRole('site_admin')->save();

    $this->assertTrue($machine->get('ssh_user')->access('edit', $owner));
    foreach ([$lead, $admin] as $account) {
      $this->assertFalse($machine->get('ssh_user')->access('edit', $account), $account->getAccountName());
    }
    $this->assertFalse($machine->access('update', $lead));
    $this->installSettingsFormDisplay('bb_machine');
    $this->assertNotNull(EntityFormDisplay::collectRenderDisplay($machine, 'settings')->getComponent('ssh_user'));
  }

  /**
   * The SSH user is a plain local user name, and never root.
   */
  #[DataProvider('sshUserProvider')]
  public function testSshUserValidation(string $value, bool $valid): void {
    $machine = $this->heartbeat($this->createUser('owner'))->getMachine();
    $this->assertInstanceOf(BbMachineInterface::class, $machine);
    $machine->set('ssh_user', $value);
    $this->assertSame($valid, $machine->get('ssh_user')->validate()->count() === 0, $value);
  }

  /**
   * SSH users and whether each is valid.
   *
   * @return array<string, array{string, bool}>
   *   The cases.
   */
  public static function sshUserProvider(): array {
    return [
      'default' => ['bakers', TRUE],
      'service' => ['_svc.build-1', TRUE],
      'upper case' => ['Christian', TRUE],
      'starts like root' => ['rooter', TRUE],
      '32 characters' => [str_repeat('x', 32), TRUE],
      '33 characters' => [str_repeat('x', 33), FALSE],
      'root' => ['root', FALSE],
      'Root' => ['Root', FALSE],
      'wildcard' => ['*', FALSE],
      'autogroup' => ['autogroup:nonroot', FALSE],
      'space' => ['a b', FALSE],
      'option' => ['-x', FALSE],
      'digit first' => ['1a', FALSE],
      'line break' => ["coder\n", FALSE],
      'root and a line break' => ["root\n", FALSE],
    ];
  }

  /**
   * An emptied SSH user is bakers, and a new owner starts with bakers.
   */
  public function testSshUserFallsBackToBakers(): void {
    $machine = $this->heartbeat($this->createUser('owner'))->getMachine();
    $this->assertInstanceOf(BbMachineInterface::class, $machine);
    $this->assertSame('bakers', $machine->getSshUser());
    $machine->set('ssh_user', NULL)->save();
    $this->assertSame('bakers', $machine->getSshUser());

    $machine->set('ssh_user', 'cw')->save();
    $machine->set('name', 'Renamed')->save();
    $this->assertSame('cw', $machine->getSshUser());
    $machine->set('owner_user_id', $this->createUser('next')->id())->save();
    $this->assertSame('bakers', $machine->getSshUser());
  }

  /**
   * The update installs the SSH user; existing machines keep bakers.
   */
  public function testSshUserUpdate(): void {
    $machine_id = $this->heartbeat($this->createUser('owner'))->getMachine()?->id();
    $updates = $this->container->get('entity.definition_update_manager');
    $updates->uninstallFieldStorageDefinition($updates->getFieldStorageDefinition('ssh_user', 'bb_machine'));

    $this->container->get('module_handler')->loadInclude('bb_core', 'install');
    bb_core_update_11012();

    $this->assertNotNull($updates->getFieldStorageDefinition('ssh_user', 'bb_machine'));
    $this->container->get('entity_type.manager')->getStorage('bb_machine')->resetCache();
    $this->assertSame('bakers', BbMachine::load($machine_id)?->get('ssh_user')->value);
  }

  /**
   * The update installs the columns; the post-update fills existing rows.
   */
  public function testUpdates(): void {
    $conductor = $this->heartbeat($this->createUser('owner'));
    $machine_id = $conductor->getMachine()?->id();
    $updates = $this->container->get('entity.definition_update_manager');
    foreach (['bb_machine', 'bb_conductor'] as $type) {
      $updates->uninstallFieldStorageDefinition($updates->getFieldStorageDefinition('assignment', $type));
    }

    $this->container->get('module_handler')->loadInclude('bb_core', 'install');
    bb_core_update_11002();
    foreach (['bb_machine', 'bb_conductor'] as $type) {
      $this->assertNotNull($updates->getFieldStorageDefinition('assignment', $type), $type);
    }
    require_once __DIR__ . '/../../../bb_core.post_update.php';
    bb_core_post_update_conductor_assignment();

    $manager = $this->container->get('entity_type.manager');
    $manager->getStorage('bb_machine')->resetCache();
    $manager->getStorage('bb_conductor')->resetCache();
    $this->assertSame('allow', BbMachine::load($machine_id)?->getAssignment());
    $this->assertSame('machine', BbConductor::load($conductor->id())?->getAssignment());
  }

  /**
   * Writes the shipped `settings` form display of an entity type.
   */
  private function installSettingsFormDisplay(string $entity_type_id): void {
    $name = sprintf('core.entity_form_display.%1$s.%1$s.settings', $entity_type_id);
    $file = dirname(DRUPAL_ROOT) . '/recipes/bakers/config/' . $name . '.yml';
    $this->assertFileExists($file);
    $data = Yaml::decode((string) file_get_contents($file));
    $data['uuid'] = $this->container->get('uuid')->generate();
    $this->container->get('config.storage')->write($name, $data);
  }

  /**
   * Registers the owner's conductor through the heartbeat.
   *
   * @param \Drupal\user\UserInterface $owner
   *   The conductor owner.
   * @param array<string, mixed> $extra
   *   Extra registration attributes.
   */
  private function heartbeat(UserInterface $owner, array $extra = []): BbConductorInterface {
    $registrar = \Drupal::service('bb_core.conductor_registrar');
    $this->assertInstanceOf(ConductorRegistrar::class, $registrar);
    return $registrar->heartbeat($owner, $extra + [
      'conductor_id' => 'mid-' . $owner->getAccountName(),
      'host_key' => self::HOST_KEY,
      'project' => 'default-project',
    ]);
  }

  /**
   * Creates a user account.
   */
  private function createUser(string $name): UserInterface {
    $user = $this->container->get('entity_type.manager')->getStorage('user')
      ->create(['name' => $name, 'status' => 1]);
    $this->assertInstanceOf(UserInterface::class, $user);
    $user->save();
    $this->addContributorEverywhere($user);
    return $user;
  }

  /**
   * Creates a project with a workspace chain the registrar can resolve.
   */
  private function createProject(string $name): void {
    $manager = $this->container->get('entity_type.manager');
    $workspace = $manager->getStorage('bb_workspace')->create(['name' => 'ws-' . $name]);
    $workspace->save();
    $group = $manager->getStorage('bb_group')->create(['name' => 'g-' . $name, 'workspace_id' => $workspace->id()]);
    $group->save();
    $team = $manager->getStorage('bb_team')->create(['name' => 't-' . $name, 'workspace_id' => $workspace->id()]);
    $team->save();
    $manager->getStorage('bb_project')
      ->create(['name' => $name, 'group_id' => $group->id(), 'teams' => [$team->id()]])
      ->save();
  }

}
