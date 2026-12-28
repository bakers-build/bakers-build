<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Schema and persistence for the bb_machine host capacity entity (BB-353).
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class MachineEntityTest extends KernelTestBase {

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
      'user',
      'og_membership',
      'bb_machine',
    ] as $type) {
      $this->installEntitySchema($type);
    }
  }

  /**
   * A machine persists host_key, capacity and owner, with no workspace field.
   */
  public function testMachinePersistsCanonicalFields(): void {
    $owner = $this->createUser('machine-owner');

    $storage = $this->container->get('entity_type.manager')->getStorage('bb_machine');
    $machine = $storage->create([
      'name' => 'dev laptop',
      'host_key' => 'cw-laptop',
      'max_parallel' => 4,
      'current_load' => 2,
      'owner_user_id' => $owner->id(),
    ]);
    $this->assertInstanceOf(BbMachineInterface::class, $machine);
    $machine->save();

    $loaded = $storage->load($machine->id());
    $this->assertInstanceOf(BbMachineInterface::class, $loaded);
    $this->assertSame('dev laptop', $loaded->label());
    $this->assertSame('cw-laptop', $loaded->getHostKey());
    $this->assertSame(4, $loaded->getMaxParallel());
    $this->assertSame(2, $loaded->getCurrentLoad());
    $this->assertFalse($loaded->hasField('workspace_id'));
    $this->assertSame((int) $owner->id(), (int) $loaded->get('owner_user_id')->target_id);

    $by_uuid = $storage->loadByProperties(['uuid' => $loaded->uuid()]);
    $this->assertCount(1, $by_uuid);
    $this->assertSame($loaded->id(), reset($by_uuid)->id());
  }

  /**
   * The address follows the direct one, then the private network's, then none.
   */
  public function testConnectionUrlIsComputed(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_machine');
    $machine = $storage->create(['name' => 'box', 'host_key' => 'Box-1']);
    $this->assertInstanceOf(BbMachineInterface::class, $machine);
    $url = static fn (): ?string => $machine->get('connection_url')->value;
    $this->assertNull($url());
    $this->assertTrue($machine->get('connection_url')->isEmpty());

    $machine->set('vpn_joined', TRUE);
    $this->assertSame('ssh://bakers@bb-box-1', $url());
    // The registrar changes loaded entities, so no value is kept.
    $machine->set('ssh_user', 'coder');
    $this->assertSame('ssh://coder@bb-box-1', $url());
    $machine->set('direct_url', 'https://example.com/box');
    $this->assertSame('https://example.com/box', $url());
    $this->assertSame([['value' => 'https://example.com/box']], $machine->get('connection_url')->getValue());
    $machine->save();
    $loaded = $storage->loadUnchanged($machine->id());
    $this->assertInstanceOf(BbMachineInterface::class, $loaded);
    $this->assertSame('https://example.com/box', $loaded->get('connection_url')->value);

    $machine->set('direct_url', NULL)->set('vpn_joined', FALSE);
    $this->assertNull($url());
    $machine->set('vpn_joined', TRUE)->set('host_key', 'my box');
    $this->assertNull($url(), 'No valid host name, no address.');
  }

  /**
   * The update sorts every stored address and is repeatable.
   */
  public function testMachineAddressUpdate(): void {
    $manager = $this->container->get('entity.definition_update_manager');
    $manager->installFieldStorageDefinition('connection_url', 'bb_machine', 'bb_core',
      BaseFieldDefinition::create('string')->setSetting('max_length', 2048));
    $addresses = [
      'Own-1' => 'ssh://coder@bb-own-1:22',
      'direct-1' => 'ssh://user@100.64.0.10:22',
      'port-1' => 'ssh://bakers@bb-port-1:2222',
      'bad_1' => 'ssh://bakers@bb-bad-1',
      'https-1' => 'https://host/path',
      'none-1' => NULL,
    ];
    foreach ($addresses as $host_key => $url) {
      $this->saveMachine($host_key);
      $this->container->get('database')->update('bb_machine')
        ->fields(['connection_url' => $url])->condition('host_key', $host_key)->execute();
    }
    $this->uninstallAddressFields();

    $this->runAddressUpdates();
    $this->runAddressUpdates();

    foreach ($addresses as $host_key => $url) {
      $machine = $this->loadMachine($host_key);
      $own = $host_key === 'Own-1';
      $this->assertSame($own, (bool) $machine->get('vpn_joined')->value, $host_key);
      $this->assertSame($own ? NULL : $url, $machine->get('direct_url')->value, $host_key);
      $this->assertSame($own ? 'ssh://bakers@bb-own-1' : $url, $machine->get('connection_url')->value, $host_key);
    }
    $this->assertNull($manager->getFieldStorageDefinition('connection_url', 'bb_machine'));
    $this->assertFalse($this->container->get('database')->schema()->fieldExists('bb_machine', 'connection_url'));
    $this->assertArrayNotHasKey('bb_machine', $manager->getChangeList());
  }

  /**
   * The update also runs before the older one ever added the address column.
   */
  public function testMachineAddressUpdateWithoutTheOldColumn(): void {
    $this->saveMachine('existing');
    $this->uninstallAddressFields();
    $this->runAddressUpdates();
    $machine = $this->loadMachine('existing');
    $this->assertNull($machine->get('connection_url')->value);
    $this->assertSame('0', $machine->get('vpn_joined')->value);
    $this->assertArrayNotHasKey('bb_machine', $this->container->get('entity.definition_update_manager')->getChangeList());
  }

  /**
   * Connection addresses persist exactly and reject unsafe input.
   */
  public function testConnectionUrlValidationAndPersistence(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_machine');
    $machine = $storage->create(['name' => 'connection', 'host_key' => 'connection']);
    $this->assertInstanceOf(BbMachineInterface::class, $machine);
    foreach ([
      NULL,
      'ssh://christian@192.168.1.20:22',
      'ssh://user%2Dname@[::1]:2222/',
      'ssh://host',
      'https://example.com/path?q=value#section',
    ] as $value) {
      $machine->set('direct_url', $value);
      $this->assertCount(0, $machine->validate()->getByField('direct_url'));
      $machine->save();
      $loaded = $storage->loadUnchanged($machine->id());
      $this->assertInstanceOf(BbMachineInterface::class, $loaded);
      $this->assertSame($value, $loaded->get('connection_url')->value);
    }
    foreach ([
      '',
      'https://host/%FF',
      'http://host',
      '/relative',
      'ssh://user:password@host',
      'https://user@host',
      'ssh://host/path',
      'ssh://host?x',
      'ssh://host#x',
      'ssh://host:0',
      'ssh://host:65536',
      'ssh://host:',
      'ssh://bad_host',
      'ssh://-bad.host',
      'ssh://999.1.1.1',
      'ssh://[bad]',
      'ssh://u@[fe80::1%25eth0]:22',
      "ssh://us\u{e9}r@host",
      "https://example.com/\u{202e}gnp.exe",
      'ssh://user%zz@host',
      'ssh://user%00@host',
      'ssh://user%20name@host',
      // Whitespace the JavaScript and PCRE classes disagree on.
      'https://host/%E1%A0%8E',
      'ssh://u%E1%A0%8E@host',
      'https://host/%EF%BB%BF',
      "ssh://host\n",
      'https://host/%zz',
      'https://host/' . str_repeat('a',
      2048),
    ] as $value) {
      $machine->set('direct_url', $value);
      $this->assertGreaterThan(0, count($machine->validate()->getByField('direct_url')), $value);
    }
  }

  /**
   * Host key is required and unique (UniqueField).
   */
  public function testHostKeyIsRequiredAndUnique(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_machine');

    $first = $storage->create([
      'name' => 'first',
      'host_key' => 'shared-host',
    ]);
    $this->assertInstanceOf(ContentEntityInterface::class, $first);
    $this->assertCount(0, $first->validate()->getByField('host_key'));
    $first->save();

    $missing = $storage->create([
      'name' => 'no-key',
    ]);
    $this->assertInstanceOf(ContentEntityInterface::class, $missing);
    $this->assertGreaterThan(0, count($missing->validate()->getByField('host_key')));

    $dup = $storage->create([
      'name' => 'second',
      'host_key' => 'shared-host',
    ]);
    $this->assertInstanceOf(ContentEntityInterface::class, $dup);
    $this->assertGreaterThan(0, count($dup->validate()->getByField('host_key')));
  }

  /**
   * Max parallel and current load default to 5 and 0 when omitted.
   */
  public function testCapacityDefaults(): void {
    $machine = $this->container->get('entity_type.manager')->getStorage('bb_machine')
      ->create([
        'name' => 'defaults',
        'host_key' => 'host-defaults',
      ]);
    $this->assertInstanceOf(BbMachineInterface::class, $machine);
    $machine->save();
    $this->assertSame(5, $machine->getMaxParallel());
    $this->assertSame(0, $machine->getCurrentLoad());
  }

  /**
   * Creates a Drupal user.
   */
  private function createUser(string $name): UserInterface {
    $user = $this->container->get('entity_type.manager')->getStorage('user')
      ->create(['name' => $name, 'status' => 1]);
    $this->assertInstanceOf(UserInterface::class, $user);
    $user->save();
    return $user;
  }

  /**
   * Saves a machine with the given host key.
   */
  private function saveMachine(string $host_key): void {
    $this->container->get('entity_type.manager')->getStorage('bb_machine')
      ->create(['name' => $host_key, 'host_key' => $host_key])->save();
  }

  /**
   * Loads the machine with the given host key.
   */
  private function loadMachine(string $host_key): BbMachineInterface {
    $machines = $this->container->get('entity_type.manager')->getStorage('bb_machine')->loadByProperties(['host_key' => $host_key]);
    $machine = reset($machines);
    $this->assertInstanceOf(BbMachineInterface::class, $machine);
    return $machine;
  }

  /**
   * Takes the schema back to before the machine address update.
   */
  private function uninstallAddressFields(): void {
    $manager = $this->container->get('entity.definition_update_manager');
    foreach (['direct_url', 'vpn_joined'] as $field) {
      $manager->uninstallFieldStorageDefinition($manager->getFieldStorageDefinition($field, 'bb_machine'));
    }
  }

  /**
   * Runs the machine address update, then the older one it replaces.
   */
  private function runAddressUpdates(): void {
    require_once DRUPAL_ROOT . '/modules/custom/bb_core/bb_core.install';
    require_once DRUPAL_ROOT . '/modules/custom/bb_core/bb_core.post_update.php';
    bb_core_update_11018();
    bb_core_post_update_machine_connection_url();
  }

}
