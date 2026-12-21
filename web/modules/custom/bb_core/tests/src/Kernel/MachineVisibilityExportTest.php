<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\bb_core\Access\MachineVisibilityExport;
use Drupal\bb_core\Access\MachineVisibilityInterface;
use Drupal\og\Og;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Drupal writes machine visibility to a file for the private-network sync.
 *
 * Per machine its machine_id and the e-mails of its active viewers, plus the
 * e-mails of blocked accounts, rewritten at the end of every request that
 * changed them and on every cron run.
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
    $this->installConfig(['system', 'user']);
    $this->installOgScopeFixture();
    $this->installConfig(['bb_api_key']);
    $this->file = $this->siteDirectory . '/machine-visibility.json';
    $this->setSetting('bb_vpn_visibility_file', $this->file);
    // Uid 1 bypasses every check, so it stays out of the fixture accounts.
    User::create(['name' => 'root', 'status' => 1])->save();

    $workspace = $this->create('bb_workspace', ['name' => 'Acme', 'slug' => 'acme']);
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
   * The file lists every machine's active viewers and the blocked accounts.
   */
  public function testTheFileListsActiveViewersAndBlockedAccounts(): void {
    self::assertSame([
      'machines' => [
        ['machine_id' => 'bot-box', 'viewers' => ['dev@example.com']],
        ['machine_id' => 'own-box', 'viewers' => ['owner@example.com']],
      ],
      'blocked' => ['gone@example.com'],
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
    self::assertSame(['gone@example.com', 'owner@example.com'], $this->read()['blocked']);

    $this->machines['own-box']->delete();
    $this->endRequest();
    self::assertSame(['bot-box'], array_column($this->read()['machines'], 'machine_id'), 'a deleted machine');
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
          Og::getMembership($this->team, $this->accounts['dev'])?->delete();
          $this->endRequest();
          // Ends the copy without running the test runner's shutdown.
          posix_kill((int) getmypid(), SIGKILL);
        }
        // Long enough for the other request to finish if nothing holds it.
        sleep(2);
      }
      return $ids;
    };
    $visibility = $this->createStub(MachineVisibilityInterface::class);
    $visibility->method('viewerIds')->willReturnCallback($viewers);
    $slow = new MachineVisibilityExport(
      $this->container->get('entity_type.manager'),
      $visibility,
      $this->container->get('logger.channel.bb_core'),
    );
    $slow->write();
    self::assertGreaterThan(0, $child);
    pcntl_waitpid($child, $status);
    $machines = $this->read()['machines'];
    array_map(unlink(...), glob($directory . '/*') ?: []);
    rmdir($directory);
    self::assertSame(['machine_id' => 'bot-box', 'viewers' => []], $machines[0]);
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
