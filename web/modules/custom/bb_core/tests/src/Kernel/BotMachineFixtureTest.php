<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\DefaultContent\Finder;
use Drupal\Core\DefaultContent\Importer;
use Drupal\KernelTests\KernelTestBase;
use Drupal\bb_core\Access\MachineVisibilityInterface;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\bb_core\Entity\BbWorkspace;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The recipe-test world's bot machine is seen by north-lead, not south-lead.
 *
 * Imports the shipped bb_e2e files that make the machine visible: the bot, its
 * team (owned by north-lead), the bot's seats, north-lead's workspace rank and
 * the machine. The personas themselves are created here, because their files
 * carry fields of modules this test does not install.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class BotMachineFixtureTest extends KernelTestBase {

  use OgScopeFixtureTrait;

  /**
   * The bb_e2e content files the machine's visibility rests on.
   */
  private const FILES = [
    'user/685a0000-0000-4000-8000-000000000001.yml',
    'bb_team/685a0000-0000-4000-8000-000000000006.yml',
    'og_membership/685a0000-0000-4000-8000-000000000002.yml',
    'og_membership/685a0000-0000-4000-8000-000000000005.yml',
    'og_membership/dbd10000-0000-4000-8000-000000000002.yml',
    'bb_machine/b0770000-0000-4000-8000-000000000001.yml',
  ];

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'serialization', 'options', 'image', 'file',
    'text', 'link', 'filter', 'markdown_easy', 'field', 'state_machine', 'entity', 'og',
    'consumers', 'simple_oauth', 'views', 'island', 'bb_core', 'bb_api_key',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_workspace', 'bb_group', 'bb_team',
      'bb_project', 'bb_machine', 'bb_conductor', 'consumer', 'oauth2_token',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user']);
    $this->installOgScopeFixture();
    $this->installConfig(['bb_api_key']);
    // Uid 1 bypasses every check, so it stays out of the personas.
    User::create(['name' => 'root', 'status' => 1])->save();
    User::create(['name' => 'north-lead', 'uuid' => 'dbe50000-0000-4000-8000-000000000001', 'status' => 1])->save();
    User::create(['name' => 'south-lead', 'uuid' => 'e2dd7e68-3ccc-5a4d-8c92-93817c8e0932', 'status' => 1])->save();
    $this->container->get('entity_type.manager')->getStorage('bb_workspace')
      ->create(['name' => 'Northside Bakery', 'slug' => 'bakers', 'uuid' => BbWorkspace::DEFAULT_UUID])
      ->save();

    $source = $this->root . '/../recipes/bb_e2e/content';
    $directory = $this->siteDirectory . '/bot-machine-content';
    foreach (self::FILES as $file) {
      $target = $directory . '/' . $file;
      self::assertTrue(is_dir(dirname($target)) || mkdir(dirname($target), 0777, TRUE));
      self::assertTrue(copy($source . '/' . $file, $target), "$file exists in bb_e2e.");
    }
    $importer = $this->container->get(Importer::class);
    self::assertInstanceOf(Importer::class, $importer);
    $importer->importContent(new Finder($directory));
  }

  /**
   * P1: north-lead may reach the bot's machine, south-lead may not.
   */
  public function testNorthLeadSeesTheBotMachineAndSouthLeadDoesNot(): void {
    $repository = $this->container->get('entity.repository');
    $machine = $repository->loadEntityByUuid('bb_machine', 'b0770000-0000-4000-8000-000000000001');
    self::assertInstanceOf(BbMachineInterface::class, $machine);
    self::assertSame('north-bot-runner', $machine->label());

    $visibility = $this->container->get(MachineVisibilityInterface::class);
    self::assertInstanceOf(MachineVisibilityInterface::class, $visibility);
    $viewers = $visibility->viewerIds($machine);
    $north = $repository->loadEntityByUuid('user', 'dbe50000-0000-4000-8000-000000000001');
    $south = $repository->loadEntityByUuid('user', 'e2dd7e68-3ccc-5a4d-8c92-93817c8e0932');
    self::assertNotNull($north);
    self::assertNotNull($south);
    self::assertContains((int) $north->id(), $viewers);
    self::assertNotContains((int) $south->id(), $viewers);
  }

}
