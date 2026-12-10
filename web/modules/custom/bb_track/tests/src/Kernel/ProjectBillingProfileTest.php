<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_track\Entity\Account;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Every new project gets exactly one active, editable Internal default.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class ProjectBillingProfileTest extends WorkTimeTestBase {

  /**
   * {@inheritdoc}
   *
   * A real lock backend, so a concurrent holder can actually refuse it.
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('lock', DatabaseLockBackend::class)
      ->addArgument(new Reference('database'));
  }

  /**
   * A default that cannot be created rolls the whole project creation back.
   */
  public function testProjectCreationRollsBackWhenTheDefaultFails(): void {
    if ($this->container->get('database')->driver() === 'mysql') {
      // WorkTimeMutation uses GET_LOCK there, not the lock service.
      self::markTestSkipped('Holds the lock through the lock service only.');
    }
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_project');
    $concurrent = new DatabaseLockBackend($this->container->get('database'));
    self::assertTrue($concurrent->acquire('bb_track:assignments'));

    try {
      $this->freshProject('Blocked project');
      self::fail('Project creation succeeded while its default could not be created.');
    }
    catch (EntityStorageException $error) {
      self::assertStringContainsString('Refresh and retry', $error->getMessage());
    }
    finally {
      $concurrent->releaseAll();
    }

    self::assertSame([], $storage->loadByProperties(['name' => 'Blocked project']));
    $retried = $this->freshProject('Blocked project');
    self::assertNotNull($this->container->get('bb_track.assignments')->defaultAccount((int) $retried->id()));
  }

  /**
   * A project created while a concurrent creation holds the lock waits for it.
   */
  public function testProjectCreationWaitsForAConcurrentHolder(): void {
    $other_group = $this->container->get('entity_type.manager')->getStorage('bb_group')->create([
      'name' => 'Other customer',
      'workspace_id' => $this->fixtureWorkspace()->id(),
      'owner_user_id' => $this->project->get('owner_user_id')->target_id,
    ]);
    $other_group->save();
    $assignments = $this->container->get('bb_track.assignments');

    foreach (['Waiting project' => NULL, 'Other waiting' => (int) $other_group->id()] as $name => $group_id) {
      $release = $this->holdLockBriefly('bb_track:assignments', 1);
      $project = $this->freshProject($name, $group_id);
      $release();

      self::assertCount(1, array_filter(
        $assignments->accounts((int) $project->id()),
        static fn (Account $account) => $account->get('is_default')->value && $account->get('active')->value,
      ), $name);
    }
  }

  /**
   * Holds a WorkTimeMutation lock in another request for a few seconds.
   *
   * On MySQL a child process holds GET_LOCK until it exits; elsewhere a lock
   * service entry expires after the hold.
   *
   * @return callable
   *   Waits for the holder to end.
   */
  private function holdLockBriefly(string $key, int $seconds): callable {
    $database = $this->container->get('database');
    if ($database->driver() !== 'mysql') {
      self::assertTrue((new DatabaseLockBackend($database))->acquire($key, $seconds));
      return static fn() => NULL;
    }
    $options = $database->getConnectionOptions();
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s', $options['host'], $options['port'] ?? 3306, $options['database']);
    $code = '$pdo = new PDO($argv[1], $argv[2], $argv[3]);'
      . '$held = $pdo->query("SELECT GET_LOCK(" . $pdo->quote($argv[4]) . ", 0)")->fetchColumn();'
      . 'echo $held, "\n"; sleep((int) $argv[5]);';
    $process = proc_open(
      [PHP_BINARY, '-r', $code, $dsn, $options['username'], $options['password'], $key, (string) $seconds],
      [1 => ['pipe', 'w']],
      $pipes,
    );
    self::assertSame('1', trim((string) fgets($pipes[1])));
    return static fn() => proc_close($process);
  }

  /**
   * UI and non-UI (direct entity storage) creation both get one default.
   */
  public function testProjectCreationCreatesExactlyOneActiveDefault(): void {
    $project = $this->freshProject('Fresh project');
    $assignments = $this->container->get('bb_track.assignments');
    $default = $assignments->defaultAccount((int) $project->id());
    self::assertInstanceOf(Account::class, $default);
    self::assertSame('Fresh project', (string) $default->label());
    self::assertSame('', (string) $default->get('external_id')->value);
    self::assertTrue((bool) $default->get('active')->value);
    self::assertTrue($default->get('tickets')->isEmpty());
    self::assertTrue((bool) $default->get('is_default')->value);
  }

  /**
   * A fresh project, created directly through entity storage (non-UI path).
   */
  private function freshProject(string $name, ?int $group_id = NULL): BbProjectInterface {
    $project = $this->container->get('entity_type.manager')->getStorage('bb_project')->create([
      'name' => $name,
      'key' => strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $name), 0, 6)),
      'group_id' => $group_id ?? $this->project->get('group_id')->target_id,
      'owner_user_id' => $this->project->get('owner_user_id')->target_id,
      // A team, so the project is not private to whoever saved it.
      'teams' => $this->project->get('teams')->getValue(),
    ]);
    $project->save();
    assert($project instanceof BbProjectInterface);
    return $project;
  }

  /**
   * Ordinary saves of an existing project never add a second active default.
   */
  public function testOrdinaryProjectSaveDoesNotDuplicateTheDefault(): void {
    $project = $this->freshProject('Resave project');
    $assignments = $this->container->get('bb_track.assignments');
    $before = $assignments->defaultAccount((int) $project->id());
    $project->set('name', 'Resave project, renamed')->save();
    $after = $assignments->defaultAccount((int) $project->id());
    self::assertSame((int) $before->id(), (int) $after->id());
    self::assertCount(1, array_filter(
      $assignments->accounts((int) $project->id()),
      static fn (Account $account) => (bool) $account->get('is_default')->value,
    ));
  }

  /**
   * Calling the creation operation twice for the same project is idempotent.
   */
  public function testCreateDefaultAccountIsIdempotent(): void {
    $project = $this->freshProject('Idempotent project');
    $assignments = $this->container->get('bb_track.assignments');
    $first = $assignments->defaultAccount((int) $project->id());
    $second = $assignments->createDefaultAccount($project);
    self::assertSame((int) $first->id(), (int) $second->id());
  }

}
