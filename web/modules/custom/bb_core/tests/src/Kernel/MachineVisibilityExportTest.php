<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\bb_core\Access\MachineVisibilityExport;
use Drupal\bb_core\Access\MachineVisibilityInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\og\Og;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Drupal writes machine visibility to a file for the private-network sync.
 *
 * Per machine its machine_id, its network's login server and the e-mails of its
 * active viewers, plus the active accounts, rewritten at the end of
 * every request that changed them and on every cron run.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class MachineVisibilityExportTest extends KernelTestBase {

  use OgScopeFixtureTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'serialization', 'options', 'image', 'file',
    'text', 'link', 'filter', 'field', 'state_machine', 'entity', 'og',
    'consumers', 'simple_oauth', 'views', 'path_alias', 'bb_core', 'bb_api_key',
  ];

  /**
   * Fixture accounts by name.
   *
   * @var array<string, \Drupal\user\UserInterface>
   */
  private array $accounts = [];

  /**
   * Fixture machines by machine_id.
   *
   * @var array<string, \Drupal\Core\Entity\ContentEntityInterface>
   */
  private array $machines = [];

  /**
   * The workspace of the bot and its team.
   */
  private ContentEntityInterface $workspace;

  /**
   * The team the bot and its developers sit in.
   */
  private ContentEntityInterface $team;

  /**
   * The visibility file.
   */
  private string $file;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $types = [
      'user', 'og_membership', 'bb_workspace', 'bb_group', 'bb_team', 'bb_project',
      'bb_machine', 'bb_conductor', 'consumer', 'oauth2_token', 'bb_ticket', 'bb_run',
    ];
    foreach ($types as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user']);
    $this->installOgScopeFixture();
    $this->installConfig(['bb_api_key']);
    $this->file = $this->siteDirectory . '/machine-visibility.json';
    $this->setSetting('bb_vpn_visibility_file', $this->file);
    // Uid 1 bypasses every check, so it stays out of the fixture accounts.
    User::create(['name' => 'root', 'status' => 1])->save();

    $this->provideLoginServerField();
    $workspace = $this->workspace = $this->create('bb_workspace', ['name' => 'Acme', 'slug' => 'acme']);
    $this->team = $this->create('bb_team', ['name' => 'Core', 'workspace_id' => $workspace->id()]);
    // A service account has no e-mail, so it is never a viewer.
    $bot = $this->account('bot', $workspace);
    $this->addMembership($workspace, $bot, ['contributor']);
    $this->addMembership($this->team, $bot);
    foreach (['dev', 'gone'] as $name) {
      $this->addMembership($workspace, $this->account($name), ['contributor']);
      $this->addMembership($this->team, $this->accounts[$name]);
    }
    $this->accounts['gone']->block()->save();
    $this->account('owner');

    $this->machine('bot-box', $bot);
    $this->machine('own-box', $this->accounts['owner']);
    $this->endRequest();
  }

  /**
   * The file lists every machine's active viewers and the active accounts.
   */
  public function testTheFileListsActiveViewersAndAccounts(): void {
    self::assertSame([
      'machines' => [
        ['machine_id' => 'bot-box', 'login_server' => NULL, 'viewers' => ['dev@example.com']],
        ['machine_id' => 'own-box', 'login_server' => NULL, 'viewers' => ['owner@example.com']],
      ],
      // No bot, which has no e-mail, and no blocked account.
      'accounts' => $this->listed('dev', 'owner'),
    ], $this->read());
  }

  /**
   * Each revocation is in the file once its request ends.
   */
  public function testRevocationsRewriteTheFileWhenTheRequestEnds(): void {
    Og::getMembership($this->team, $this->accounts['dev'])?->delete();
    $this->endRequest();
    self::assertSame([], $this->read()['machines'][0]['viewers'], 'a developer removed from the team');

    $this->accounts['owner']->block()->save();
    $this->endRequest();
    self::assertSame([], $this->read()['machines'][1]['viewers'], 'a blocked owner');
    self::assertSame($this->listed('dev'), $this->read()['accounts']);

    $this->accounts['dev']->setEmail('new@example.com')->save();
    $this->endRequest();
    self::assertSame(['new@example.com'], array_column($this->read()['accounts'], 'mail'), 'a changed e-mail');

    $this->accounts['dev']->delete();
    $this->endRequest();
    self::assertSame([], $this->read()['accounts'], 'a deleted account');

    $this->machines['own-box']->delete();
    $this->endRequest();
    self::assertSame(['bot-box'], array_column($this->read()['machines'], 'machine_id'), 'a deleted machine');
  }

  /**
   * A machine belongs to the network its runners' workspaces name.
   */
  public function testLoginServerFollowsTheWorkspacesOfTheRunners(): void {
    $acme = $this->runner('acme-runner', $this->workspace);
    $this->endRequest();
    self::assertNull($this->loginServer(), 'a workspace without a login server');

    $this->workspace->set('vpn_login_server', 'https://vpn.acme.test')->save();
    $this->endRequest();
    self::assertSame('https://vpn.acme.test', $this->loginServer());

    $plain = $this->create('bb_workspace', ['name' => 'Plain', 'slug' => 'plain']);
    $this->runner('plain-runner', $plain);
    $this->endRequest();
    self::assertSame('https://vpn.acme.test', $this->loginServer(), 'a second workspace without a login server');

    $plain->set('vpn_login_server', 'https://vpn.plain.test')->save();
    $this->endRequest();
    self::assertNull($this->loginServer(), 'two different login servers');

    $acme->delete();
    $this->endRequest();
    self::assertSame('https://vpn.plain.test', $this->loginServer(), 'a deleted runner');
  }

  /**
   * Two spellings of one login server are one network, another port is not.
   */
  public function testLoginServersAreComparedByHost(): void {
    $this->workspace->set('vpn_login_server', 'https://vpn.acme.test')->save();
    $this->runner('acme-runner', $this->workspace);
    $other = $this->create('bb_workspace', [
      'name' => 'Other',
      'slug' => 'other',
      'vpn_login_server' => 'https://VPN.acme.test:443/',
    ]);
    $this->runner('other-runner', $other);
    $this->endRequest();
    self::assertSame('vpn.acme.test', strtolower((string) parse_url((string) $this->loginServer(), PHP_URL_HOST)));

    $other->set('vpn_login_server', 'https://vpn.acme.test:8443')->save();
    $this->endRequest();
    self::assertNull($this->loginServer());
  }

  /**
   * The login server follows a moved runner, project and group.
   */
  public function testLoginServerFollowsMoves(): void {
    $this->workspace->set('vpn_login_server', 'https://vpn.acme.test')->save();
    $other = $this->create('bb_workspace', [
      'name' => 'Other',
      'slug' => 'other',
      'vpn_login_server' => 'https://vpn.other.test',
    ]);
    $acme_group = $this->create('bb_group', ['name' => 'Acme', 'workspace_id' => $this->workspace->id()]);
    $other_group = $this->create('bb_group', ['name' => 'Other', 'workspace_id' => $other->id()]);
    $other_project = $this->create('bb_project', ['name' => 'Other', 'group_id' => $other_group->id()]);
    $runner = $this->runner('acme-runner', $this->workspace);
    $this->endRequest();
    self::assertSame('https://vpn.acme.test', $this->loginServer());

    $runner->set('project_id', $other_project->id())->save();
    $this->endRequest();
    self::assertSame('https://vpn.other.test', $this->loginServer(), 'a runner moved to another project');

    $other_project->set('group_id', $acme_group->id())->save();
    $this->endRequest();
    self::assertSame('https://vpn.acme.test', $this->loginServer(), 'a project moved to another group');

    $acme_group->set('workspace_id', $other->id())->save();
    $this->endRequest();
    self::assertSame('https://vpn.other.test', $this->loginServer(), 'a group moved to another workspace');
  }

  /**
   * A heartbeat leaves the file alone; a new owner or runner target does not.
   */
  public function testOnlyRelevantChangesRewriteTheFile(): void {
    $runner = $this->runner('acme-runner', $this->workspace);
    $this->endRequest();
    unlink($this->file);

    $this->machines['bot-box']->set('daemon', 'running')->set('current_load', 3)->save();
    $runner->set('last_seen', 1700000000)->set('status', 'online')->save();
    $this->workspace->set('name', 'Acme Ltd')->save();
    $this->endRequest();
    self::assertFileDoesNotExist($this->file);

    $this->machines['bot-box']->set('owner_user_id', $this->accounts['owner']->id())->save();
    $this->endRequest();
    self::assertSame(['owner@example.com'], $this->read()['machines'][0]['viewers']);

    unlink($this->file);
    $runner->set('machine', $this->machines['own-box']->id())->save();
    $this->endRequest();
    self::assertFileExists($this->file);
  }

  /**
   * Writing the file keeps the entity cache every other request relies on.
   */
  public function testWritingKeepsThePersistentEntityCache(): void {
    $cache = $this->container->get('cache.entity');
    $cache->set('values:bb_ticket:1', 'cached');
    $this->container->get('bb_core.machine_visibility_export')->write();
    self::assertNotFalse($cache->get('values:bb_ticket:1'));
  }

  /**
   * Cron rewrites the file even when no request changed anything.
   */
  public function testCronRewritesTheFile(): void {
    unlink($this->file);
    $this->container->get('module_handler')->invoke('bb_core', 'cron');
    self::assertSame(['bot-box', 'own-box'], array_column($this->read()['machines'], 'machine_id'));
  }

  /**
   * Without the setting nothing is written.
   */
  public function testNothingIsWrittenWithoutTheSetting(): void {
    unlink($this->file);
    $this->setSetting('bb_vpn_visibility_file', '');
    $this->accounts['owner']->block()->save();
    $this->endRequest();
    $this->container->get('module_handler')->invoke('bb_core', 'cron');
    self::assertFileDoesNotExist($this->file);
  }

  /**
   * A file that cannot be written never fails the change that caused it.
   */
  public function testAnUnwritableFileNeverFailsTheChange(): void {
    $this->setSetting('bb_vpn_visibility_file', $this->siteDirectory . '/missing-dir/machine-visibility.json');
    $this->accounts['owner']->block()->save();
    $this->endRequest();
    self::assertTrue(User::load($this->accounts['owner']->id())?->isBlocked());
    self::assertFileDoesNotExist($this->siteDirectory . '/missing-dir/machine-visibility.json');
  }

  /**
   * A revocation survives a slower request that computed the file before it.
   *
   * A forked process is the second request: it revokes while the first one is
   * between computing and publishing the file.
   */
  public function testRevocationSurvivesSlowerConcurrentRequest(): void {
    // The site directory is a virtual one that no other process sees.
    $directory = sys_get_temp_dir() . '/machine-visibility-' . bin2hex(random_bytes(4));
    mkdir($directory);
    $this->file = $directory . '/machine-visibility.json';
    $this->setSetting('bb_vpn_visibility_file', $this->file);
    $child = 0;
    $viewers = function ($machine) use (&$child): array {
      $ids = $this->container->get('bb_core.machine_visibility')->viewerIds($machine);
      if ($child === 0) {
        $child = pcntl_fork();
        if ($child === 0) {
          try {
            Og::getMembership($this->team, $this->accounts['dev'])?->delete();
            $this->endRequest();
          }
          finally {
            // Ends the copy without running the test runner's shutdown.
            posix_kill((int) getmypid(), SIGKILL);
          }
        }
        $this->awaitBlockedOrEnded($child);
      }
      return $ids;
    };
    $visibility = $this->createStub(MachineVisibilityInterface::class);
    $visibility->method('viewerIds')->willReturnCallback($viewers);
    $slow = new MachineVisibilityExport(
      $this->container->get('entity_type.manager'),
      $visibility,
      $this->container->get('bb_core.workspace_resolver'),
      $this->container->get('entity.memory_cache'),
      $this->container->get('logger.channel.bb_core'),
    );
    $running = FALSE;
    try {
      $slow->write();
      self::assertGreaterThan(0, $child);
      $running = !$this->ended($child);
      self::assertFalse($running, 'The second request did not end.');
      self::assertSame(['machine_id' => 'bot-box', 'login_server' => NULL, 'viewers' => []], $this->read()['machines'][0]);
    }
    finally {
      if ($running) {
        posix_kill($child, SIGKILL);
        pcntl_waitpid($child, $status);
      }
      array_map(unlink(...), glob($directory . '/*') ?: []);
      rmdir($directory);
    }
  }

  /**
   * Waits for a child process to end; FALSE when it still runs after 20 s.
   */
  private function ended(int $pid): bool {
    $deadline = microtime(TRUE) + 20;
    while (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
      if (microtime(TRUE) > $deadline) {
        return FALSE;
      }
      usleep(10000);
    }
    return TRUE;
  }

  /**
   * Waits until a process waits for a file lock or has ended.
   */
  private function awaitBlockedOrEnded(int $pid): void {
    $deadline = microtime(TRUE) + 20;
    while (microtime(TRUE) < $deadline) {
      // A child that ended stays a zombie (Z) until it is waited for.
      $stat = (string) @file_get_contents("/proc/$pid/stat");
      if ($stat === '' || str_contains($stat, ') Z ')) {
        return;
      }
      if (preg_match("/-> FLOCK .* $pid /", (string) file_get_contents('/proc/locks')) === 1) {
        return;
      }
      usleep(10000);
    }
    self::fail('The second request neither ended nor waited for the lock.');
  }

  /**
   * Adds the workspace's login server field where the entity lacks it.
   */
  private function provideLoginServerField(): void {
    // shortcut: a stand-in, remove once bb_workspace declares the field.
    $definitions = $this->container->get('entity_field.manager')->getBaseFieldDefinitions('bb_workspace');
    if (isset($definitions['vpn_login_server'])) {
      return;
    }
    $field = ['field_name' => 'vpn_login_server', 'entity_type' => 'bb_workspace'];
    FieldStorageConfig::create($field + ['type' => 'string'])->save();
    FieldConfig::create($field + ['bundle' => 'bb_workspace'])->save();
  }

  /**
   * The login server the file names for the bot's machine.
   */
  private function loginServer(): ?string {
    return $this->read()['machines'][0]['login_server'];
  }

  /**
   * Creates a runner on the bot's machine for a project of a workspace.
   */
  private function runner(string $id, ContentEntityInterface $workspace): ContentEntityInterface {
    $group = $this->create('bb_group', ['name' => $id, 'workspace_id' => $workspace->id()]);
    $project = $this->create('bb_project', ['name' => $id, 'group_id' => $group->id()]);
    return $this->create('bb_conductor', [
      'conductor_id' => $id,
      'label' => $id,
      'project_id' => $project->id(),
      'machine' => $this->machines['bot-box']->id(),
      'owner_user_id' => $this->accounts['bot']->id(),
    ]);
  }

  /**
   * Ends the request as the kernel does: services needing destruction run.
   */
  private function endRequest(): void {
    $services = $this->container->getParameter('kernel.destructable_services');
    self::assertIsArray($services);
    self::assertContains('bb_core.machine_visibility_export', $services);
    $this->container->get('bb_core.machine_visibility_export')->destruct();
  }

  /**
   * The decoded visibility file.
   *
   * @return array<string, mixed>
   *   The file's content.
   */
  private function read(): array {
    self::assertFileExists($this->file);
    $data = json_decode((string) file_get_contents($this->file), TRUE, flags: JSON_THROW_ON_ERROR);
    self::assertIsArray($data);
    return $data;
  }

  /**
   * The file's entries of fixture accounts.
   *
   * @return list<array{uuid: string, mail: string}>
   *   One entry per name.
   */
  private function listed(string ...$names): array {
    return array_values(array_map(fn (string $name): array => [
      'uuid' => (string) $this->accounts[$name]->uuid(),
      'mail' => $name . '@example.com',
    ], $names));
  }

  /**
   * Creates an active account; a workspace makes it a service account.
   */
  private function account(string $name, ?ContentEntityInterface $workspace = NULL): UserInterface {
    $user = User::create([
      'name' => $name,
      'mail' => $workspace === NULL ? $name . '@example.com' : NULL,
      'status' => 1,
      'bb_service_workspace' => $workspace?->id(),
    ]);
    $user->save();
    return $this->accounts[$name] = $user;
  }

  /**
   * Creates a machine owned by one account.
   */
  private function machine(string $machine_id, UserInterface $owner): void {
    $this->machines[$machine_id] = $this->create('bb_machine', [
      'name' => $machine_id,
      'host_key' => $machine_id,
      'owner_user_id' => $owner->id(),
    ]);
  }

  /**
   * Creates and saves an entity of the given type.
   *
   * @param string $entity_type_id
   *   The entity type id.
   * @param array<string, mixed> $values
   *   The field values.
   */
  private function create(string $entity_type_id, array $values): ContentEntityInterface {
    $entity = $this->container->get('entity_type.manager')->getStorage($entity_type_id)->create($values);
    self::assertInstanceOf(ContentEntityInterface::class, $entity);
    $entity->save();
    return $entity;
  }

}
