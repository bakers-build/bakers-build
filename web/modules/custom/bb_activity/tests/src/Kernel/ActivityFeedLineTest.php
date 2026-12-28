<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_activity\Kernel;

use Drupal\Tests\bb_core\Kernel\OgScopeFixtureTrait;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\ui_patterns\SourcePluginBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * How the activity feed words one row of each kind.
 */
#[Group('bb_activity')]
#[RunTestsInSeparateProcesses]
final class ActivityFeedLineTest extends KernelTestBase {

  use OgScopeFixtureTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og', 'link', 'text', 'filter', 'island',
    'ui_patterns',
    'bb_core', 'bb_activity',
  ];

  /**
   * The ticket every row belongs to.
   */
  private BbTicketInterface $ticket;

  /**
   * A run of the ticket that took 125 seconds.
   */
  private BbRunInterface $run;

  /**
   * The run's conductor.
   */
  private ContentEntityInterface $conductor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_workspace', 'bb_group', 'bb_team',
      'bb_project', 'bb_machine', 'bb_conductor', 'bb_ticket',
      'bb_activity', 'bb_notification_setting', 'bb_comment', 'bb_thread', 'bb_run',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user']);
    $this->installOgScopeFixture();
    // A real site has the anonymous account; uid-0 rows load it.
    $this->entity('user', ['uid' => 0, 'name' => '']);
    // Uid 1 reads every row, run and conductor.
    $this->setUpCurrentUser(['uid' => 1], ['administer bakers']);
    $this->container->get('router.builder')->rebuild();
    $workspace = $this->entity('bb_workspace', ['name' => 'Feed', 'slug' => 'feed']);
    $group = $this->entity('bb_group', ['name' => 'Group', 'workspace_id' => $workspace->id()]);
    $project = $this->entity('bb_project', ['name' => 'Project', 'key' => 'FEED', 'group_id' => $group->id()]);
    $ticket = $this->entity('bb_ticket', [
      'title' => 'Feed lines',
      'workflow' => 'bb_work',
      'project_id' => $project->id(),
    ]);
    self::assertInstanceOf(BbTicketInterface::class, $ticket);
    $this->ticket = $ticket;
    $machine = $this->entity('bb_machine', ['name' => 'Machine', 'host_key' => 'host-feed']);
    $this->conductor = $this->entity('bb_conductor', [
      'conductor_id' => 'feed-node',
      'label' => 'feed-node',
      'owner_user_id' => 1,
      'status' => 'online',
      'machine' => $machine->id(),
      'states' => ['working'],
    ]);
    $run = $this->entity('bb_run', [
      'ticket_id' => $ticket->id(),
      'conductor_id' => $this->conductor->id(),
      'owner_user_id' => 1,
      'state' => 'claimed',
      'state_at_start' => 'working',
      'duration_s' => 125,
    ]);
    self::assertInstanceOf(BbRunInterface::class, $run);
    $this->run = $run;
  }

  /**
   * A created row names the first state.
   */
  public function testCreatedRowNamesFirstState(): void {
    $props = $this->line(['kind' => 'created', 'new_state' => 'qualification']);
    self::assertSame('created', $props['tag']);
    self::assertSame('created in Qualification', $props['statement']);
    self::assertArrayNotHasKey('role', $props);
  }

  /**
   * A status row with its run is the agent's, with conductor and duration.
   */
  public function testStatusRowWithRunShowsAgentRoleDurationAndRunLink(): void {
    $props = $this->line([
      'kind' => 'status_changed',
      'previous_state' => 'working',
      'new_state' => 'review',
      'run_id' => $this->run->id(),
      'conductor_id' => $this->conductor->id(),
    ]);
    self::assertSame('status', $props['tag']);
    self::assertSame('moved from Working to Review', $props['statement']);
    self::assertSame('agent', $props['role']);
    self::assertContains('feed-node', $props['facts']);
    self::assertContains($this->interval(125), $props['facts']);
    self::assertSame(['Run #' . $this->run->id()], array_column($props['links'], 'title'));
  }

  /**
   * A status row without a run is a person's change, without facts.
   */
  public function testStatusRowWithoutRunIsHuman(): void {
    $props = $this->line(['kind' => 'status_changed', 'previous_state' => 'qualification', 'new_state' => 'plan']);
    self::assertSame('human', $props['role']);
    self::assertSame('moved from Qualification to Plan', $props['statement']);
    $props = $this->line(['kind' => 'status_changed', 'previous_state' => '', 'new_state' => 'working']);
    self::assertSame('moved to Working', $props['statement']);
    self::assertArrayNotHasKey('facts', $props);
  }

  /**
   * A claim row says work started in the step and shows no duration.
   */
  public function testClaimRowStartsWorkWithoutDuration(): void {
    $props = $this->line([
      'kind' => 'claimed',
      'step' => 'working',
      'run_id' => $this->run->id(),
      'conductor_id' => $this->conductor->id(),
    ]);
    self::assertSame('started', $props['tag']);
    self::assertSame('started work in Working', $props['statement']);
    self::assertSame('agent', $props['role']);
    self::assertSame(['feed-node'], $props['facts']);
  }

  /**
   * An ended-run row names the run's outcome and its duration.
   */
  public function testEndedRunRowNamesItsOutcome(): void {
    $this->run->setRunState('cancelled')->save();
    $props = $this->line([
      'kind' => 'run_ended',
      'step' => 'working',
      'run_id' => $this->run->id(),
      'conductor_id' => $this->conductor->id(),
    ]);
    self::assertSame('cancelled', $props['tag']);
    self::assertSame('run cancelled in Working', $props['statement']);
    self::assertContains($this->interval(125), $props['facts']);
  }

  /**
   * A failed run whose error log cannot be read keeps its row.
   */
  public function testFailedRunWithUnreadableLogKeepsItsRow(): void {
    $this->installEntitySchema('file');
    // Its path names another workspace, as after a manual move.
    $file = $this->entity('file', ['uri' => 'private://bakers-run-logs/00000000-0000-0000-0000-000000000000/x/foreign.log.gz']);
    $this->run->setRunState('failed');
    $this->run->set('error_log_file', $file->id())->save();
    $props = $this->line([
      'kind' => 'run_ended',
      'step' => 'working',
      'run_id' => $this->run->id(),
      'conductor_id' => $this->conductor->id(),
    ]);
    self::assertSame('failed', $props['tag']);
    self::assertSame('run failed in Working', $props['statement']);
  }

  /**
   * A row whose kind plugin is gone still shows, without its machine id.
   */
  public function testRowWhosePluginIsGoneShowsNoMachineId(): void {
    $props = $this->line(['kind' => 'retired_kind']);
    self::assertArrayNotHasKey('tag', $props);
    self::assertSame('recorded an event', $props['statement']);
  }

  /**
   * An agent row names the agent and the person it ran for.
   */
  public function testAgentRowNamesWhoItRanFor(): void {
    $person = $this->createUser([], 'nora-lead');
    $values = [
      'kind' => 'claimed',
      'step' => 'working',
      'run_id' => $this->run->id(),
      'conductor_id' => $this->conductor->id(),
    ];
    // A run that names no model is still the agent's, never System.
    self::assertSame('Agent on feed-node', $this->line(['actor' => 0] + $values)['author_name']);
    $this->run->set('model', 'opus')->save();
    self::assertSame('opus for nora-lead', $this->line(['actor' => $person->id()] + $values)['author_name']);
    $onConductor = $this->line(['actor' => 0] + $values);
    self::assertSame('opus on feed-node', $onConductor['author_name']);
    self::assertArrayNotHasKey('facts', $onConductor, 'The conductor the face names is not repeated.');
  }

  /**
   * A row without a run names the person, or System when nobody is recorded.
   */
  public function testRowWithoutRunNamesThePersonOrSystem(): void {
    $values = ['kind' => 'status_changed', 'previous_state' => 'plan', 'new_state' => 'working'];
    self::assertSame('System', $this->line(['actor' => 0] + $values)['author_name']);
    $person = $this->createUser([], 'nora-lead');
    self::assertSame('nora-lead', $this->line(['actor' => $person->id()] + $values)['author_name']);
  }

  /**
   * The compact row names nobody when neither a person nor a run is recorded.
   */
  public function testCompactRowNamesNobodyWhenNobodyIsRecorded(): void {
    $values = ['kind' => 'status_changed', 'previous_state' => 'plan', 'new_state' => 'working'];
    $compact = ['compact' => TRUE];
    $props = $this->line(['actor' => 0] + $values, $compact);
    self::assertArrayNotHasKey('author_name', $props);
    self::assertArrayNotHasKey('author_initials', $props);

    $person = $this->createUser([], 'nora-lead');
    self::assertSame('nora-lead', $this->line(['actor' => $person->id()] + $values, $compact)['author_name']);
    $run = ['run_id' => $this->run->id(), 'conductor_id' => $this->conductor->id()];
    self::assertSame('Agent on feed-node', $this->line(['actor' => 0] + $run + $values, $compact)['author_name']);

    // The ticket's own tab keeps its sentence, which needs a subject.
    self::assertSame('System', $this->line(['actor' => 0] + $values, ['compact' => TRUE, 'in_ticket' => TRUE])['author_name']);
  }

  /**
   * The compact row words a status change as an arrow, spoken as a sentence.
   */
  public function testCompactRowWordsStatusChangeAsArrow(): void {
    $values = ['kind' => 'status_changed', 'previous_state' => 'review', 'new_state' => 'done'];
    $props = $this->line($values, ['compact' => TRUE]);
    self::assertSame('Review → Done', $props['statement']);
    self::assertSame('Moved from Review to Done', $props['statement_label']);

    $props = $this->line(['previous_state' => ''] + $values, ['compact' => TRUE]);
    self::assertSame('Moved to Done', $props['statement']);
    self::assertArrayNotHasKey('statement_label', $props);

    $props = $this->line(['kind' => 'created', 'new_state' => 'working'], ['compact' => TRUE]);
    self::assertSame('Created in Working', $props['statement']);

    foreach ([[], ['compact' => TRUE, 'in_ticket' => TRUE]] as $settings) {
      $props = $this->line($values, $settings);
      self::assertSame('moved from Review to Done', $props['statement']);
      self::assertArrayNotHasKey('statement_label', $props);
    }
  }

  /**
   * A row's time names its exact instant for the `<time>` element and hover.
   */
  public function testRowTimeCarriesItsExactInstant(): void {
    $created = 1794154313;
    $props = $this->line(['kind' => 'created', 'new_state' => 'qualification', 'created' => $created]);
    self::assertSame($created, (new \DateTimeImmutable($props['datetime']))->getTimestamp());
    self::assertMatchesRegularExpression('/^[A-Z][a-z]{2}, \d{1,2} [A-Z][a-z]{2} \d{4}, \d{2}:\d{2} \S+$/', $props['timestamp_title']);
  }

  /**
   * Rows outside the ticket page name the ticket by identifier and title.
   */
  public function testRowNamesTheTicketTitleOutsideTheTicketPage(): void {
    $values = ['kind' => 'created', 'new_state' => 'qualification'];
    foreach ([[], ['compact' => TRUE]] as $settings) {
      $props = $this->line($values, $settings);
      self::assertSame('FEED-1', $props['subject_label']);
      self::assertSame('Feed lines', $props['subject_title']);
    }
    self::assertArrayNotHasKey('subject_title', $this->line($values, ['in_ticket' => TRUE]));
  }

  /**
   * Saves one row of the ticket and renders it as the feed does.
   *
   * @param array<string, mixed> $values
   *   Kind-specific values.
   * @param array<string, bool> $settings
   *   Source settings, e.g. compact or in_ticket.
   *
   * @return array<string, mixed>
   *   The event component's props.
   */
  private function line(array $values, array $settings = []): array {
    $activity = $this->entity('bb_activity', $values + [
      'ticket_id' => $this->ticket->id(),
      'workflow' => 'bb_work',
      'actor' => 1,
      'created' => $this->container->get('datetime.time')->getCurrentTime(),
    ]);
    $schema = $this->container->get('plugin.manager.ui_patterns_prop_type')->getDefinition('slot')['schema'];
    $source = $this->container->get('plugin.manager.ui_patterns_source')
      ->createInstance('bb_activity_event', SourcePluginBase::buildConfiguration('slot', $schema, ['source' => $settings], []));
    self::assertInstanceOf(SourcePluginBase::class, $source);
    $source->setContextValue('entity', $activity);
    $build = $source->getPropValue();
    self::assertIsArray($build);
    self::assertArrayHasKey('#props', $build);
    return $build['#props'];
  }

  /**
   * The duration fact as the feed formats it.
   */
  private function interval(int $seconds): string {
    return (string) $this->container->get('date.formatter')->formatInterval($seconds, 1);
  }

  /**
   * Creates and saves an entity.
   *
   * @param string $type
   *   Entity type ID.
   * @param array<string, mixed> $values
   *   Field values.
   */
  private function entity(string $type, array $values): ContentEntityInterface {
    $entity = $this->container->get('entity_type.manager')->getStorage($type)->create($values);
    self::assertInstanceOf(ContentEntityInterface::class, $entity);
    $entity->save();
    return $entity;
  }

}
