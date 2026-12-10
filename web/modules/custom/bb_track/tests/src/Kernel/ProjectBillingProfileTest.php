<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Form\FormState;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Form\BbProjectCreateForm;
use Drupal\bb_track\Entity\Account;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;

/**
 * Every new project gets exactly one active, editable Internal default.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class ProjectBillingProfileTest extends WorkTimeTestBase {

  /**
   * What a caller sees when time data stays locked past the wait.
   */
  private const RETRY_MESSAGE = 'Time data is being changed. Refresh and retry.';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'file',
    'image',
    'system',
    'user',
    'field',
    'options',
    'text',
    'link',
    'filter',
    'datetime',
    'entity',
    'state_machine',
    'og',
    'serialization',
    'jsonapi',
    'island',
    'bb_core',
    'bb_track',
    'tool',
  ];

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
  public function testProjectCreationWaitsForConcurrentHolder(): void {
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
   * JSON:API answers a lock held past the wait with a retryable 503.
   */
  public function testJsonApiCreationAnswersRetryableWhenTheLockStaysHeld(): void {
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    $this->container->get('router.builder')->rebuild();
    $this->container->get('current_user')->setAccount($this->creator());
    $before = $this->rowCounts();
    $request = Request::create('/jsonapi/bb_project/bb_project', 'POST', [], [], [], [], json_encode([
      'data' => [
        'type' => 'bb_project--bb_project',
        'attributes' => ['name' => 'Api blocked', 'key' => 'APIBLK'],
        'relationships' => [
          'group_id' => [
            'data' => ['type' => 'bb_group--bb_group', 'id' => $this->project->get('group_id')->entity->uuid()],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR));
    $request->headers->set('Accept', 'application/vnd.api+json');
    $request->headers->set('Content-Type', 'application/vnd.api+json');

    $release = $this->holdLockBriefly('bb_track:assignments', 7);
    // Core error_log()s every 5xx; the isolated test process fails on it.
    $error_log = ini_set('error_log', '/dev/null');
    try {
      $response = $this->container->get('http_kernel')->handle($request);
    }
    finally {
      ini_set('error_log', (string) $error_log);
      $release();
    }

    self::assertSame(503, $response->getStatusCode(), (string) $response->getContent());
    self::assertSame('5', $response->headers->get('Retry-After'));
    self::assertStringContainsString(self::RETRY_MESSAGE, (string) $response->getContent());
    self::assertSame($before, $this->rowCounts());
  }

  /**
   * The project tool reports the lock message and creates nothing.
   */
  public function testToolCreationFailsWithTheLockMessageWhenTheLockStaysHeld(): void {
    $this->container->get('current_user')->setAccount($this->creator());
    $before = $this->rowCounts();

    $release = $this->holdLockBriefly('bb_track:assignments', 7);
    $result = $this->container->get('tool.runner')->run('bakers_project_create', [
      'group' => $this->project->get('group_id')->entity->uuid(),
      'name' => 'Tool blocked',
    ])->getFormattedResult();
    $release();

    self::assertFalse($result->isSuccess());
    self::assertStringContainsString(self::RETRY_MESSAGE, (string) $result->getMessage());
    self::assertSame($before, $this->rowCounts());
  }

  /**
   * The create form shows the lock message, and the same form retries.
   */
  public function testCreateFormShowsTheLockMessageWhenTheLockStaysHeld(): void {
    // Date formats for the default display's datetime widgets.
    $this->installConfig(['system']);
    $this->container->get('current_user')->setAccount($this->creator());
    $before = $this->rowCounts();
    $values = [
      'name' => [['value' => 'Form blocked']],
      'op' => 'Create project',
      // The default display's autocomplete widgets take "Label (id)".
      'group_id' => [['target_id' => sprintf('Customer (%d)', $this->project->get('group_id')->target_id)]],
      'teams' => [['target_id' => sprintf('Time crew (%d)', $this->project->get('teams')->target_id)]],
    ];
    $form = $this->container->get('class_resolver')->getInstanceFromDefinition(BbProjectCreateForm::class);
    $form_state = (new FormState())->setValues($values);

    $release = $this->holdLockBriefly('bb_track:assignments', 7);
    $this->container->get('form_builder')->submitForm($form, $form_state);
    $release();

    self::assertSame([], $form_state->getErrors());
    self::assertTrue($form_state->isRebuilding());
    $errors = array_map('strval', $this->container->get('messenger')->messagesByType('error'));
    self::assertContains(self::RETRY_MESSAGE, $errors);
    self::assertSame($before, $this->rowCounts());

    // Submitting the rebuilt form again creates the project and its default.
    $retry = (new FormState())->setValues($values);
    $this->container->get('form_builder')->submitForm($form, $retry);
    $created = $this->container->get('entity_type.manager')->getStorage('bb_project')->loadByProperties(['name' => 'Form blocked']);
    self::assertCount(1, $created);
    self::assertInstanceOf(Account::class, $this->container->get('bb_track.assignments')->defaultAccount((int) reset($created)->id()));
  }

  /**
   * A workspace lead who may create projects.
   */
  private function creator(): UserInterface {
    $creator = $this->createUser([
      'create bb_project',
      'view bb_project',
      'edit bb_project',
      'view bb_group',
    ], 'creator');
    assert($creator instanceof UserInterface);
    $this->addMembership($this->fixtureWorkspace(), $creator, ['lead']);
    return $creator;
  }

  /**
   * How many projects and accounts are stored.
   *
   * @return array<string, int>
   *   Row counts keyed by entity type.
   */
  private function rowCounts(): array {
    $counts = [];
    foreach (['bb_project', 'bb_track_account'] as $type) {
      $counts[$type] = (int) $this->container->get('entity_type.manager')->getStorage($type)->getQuery()->accessCheck(FALSE)->count()->execute();
    }
    return $counts;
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
    if ($process === FALSE) {
      self::fail('The lock holder process did not start.');
    }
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
