<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\ui_patterns\SourcePluginBase;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Plugin\UiPatterns\Source\BbTicketDetailHeaderSource;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The ticket page header's sub-line: state, stall, runs, type and creator.
 *
 * Assignee and runner are inspector rows, so the sub-line does not repeat
 * them; an absent reference contributes no part (and therefore no stray
 * separator) rather than an empty one.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class BbTicketDetailHeaderSourceTest extends KernelTestBase {

  /**
   * The header renders completed deployment targets as accessible plain badges.
   */
  public function testClosedDeploymentBadges(): void {
    $this->installEntitySchema('bb_environment');
    $viewer = $this->createUser(['administer bakers']);
    self::assertInstanceOf(UserInterface::class, $viewer);
    $this->container->get('current_user')->setAccount($viewer);
    $etm = $this->container->get('entity_type.manager');
    $type = $etm->getStorage('bb_term')->create(['vid' => 'type', 'name' => 'ship']);
    $type->save();
    $environment = $etm->getStorage('bb_environment')->create(['name' => 'develop', 'project_id' => $this->projectId]);
    $environment->save();
    $ticket = $this->createTicket();
    $deployment = $this->createTicket([
      'ticket_type' => $type->id(),
      'environments' => [$environment->id()],
      'referenced_tickets' => [$ticket->id()],
    ]);
    $definition = $this->container->get('plugin.manager.ui_patterns_prop_type')->getDefinition('slot')['schema'];
    $source = $this->container->get('plugin.manager.ui_patterns_source')->createInstance(
      'bb_ticket_detail_header',
      SourcePluginBase::buildConfiguration('content', $definition, [], []),
    );
    self::assertInstanceOf(BbTicketDetailHeaderSource::class, $source);
    $source->setContextValue('entity', $ticket);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $renderer = $this->container->get('renderer');
    $build = $source->getPropValue();
    self::assertStringNotContainsString('Deployed to develop', (string) $renderer->renderInIsolation($build));
    $deployment->set('closed', TRUE)->save();
    $build = $source->getPropValue();
    $html = (string) $renderer->renderInIsolation($build);
    self::assertStringContainsString('Deployed to develop', $html);
    self::assertStringContainsString('data-badge-label>develop', $html);
    self::assertStringNotContainsString('<a ', $html);
  }

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og', 'ui_patterns',
    'link', 'text', 'bb_core',
  ];

  /**
   * The project the tickets belong to.
   */
  private int $projectId;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // BbTicket::preSave() reaches into runs, so bb_run must exist too.
    foreach ([
      'user', 'og_membership', 'bb_group', 'bb_project', 'bb_conductor',
      'bb_ticket', 'bb_comment', 'bb_run', 'bb_term',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['user']);
    // UID 1 dummy so entity ownership checks never land on UID 0.
    $this->createUser([], 'uid1-dummy');
    $project = $this->container->get('entity_type.manager')
      ->getStorage('bb_project')
      ->create(['name' => 'header-project']);
    $project->save();
    $this->projectId = (int) $project->id();
  }

  /**
   * Creates and saves a ticket in this test's project.
   *
   * @param array<string, mixed> $values
   *   Extra field values merged over the defaults.
   */
  private function createTicket(array $values = []): BbTicketInterface {
    $ticket = $this->container->get('entity_type.manager')
      ->getStorage('bb_ticket')
      ->create($values + [
        'title' => 'Header ticket',
        'workflow' => 'bb_work',
        'project_id' => $this->projectId,
      ]);
    $this->assertInstanceOf(BbTicketInterface::class, $ticket);
    $ticket->save();
    return $ticket;
  }

  /**
   * The sub-line names the creator; the assignee is an inspector row.
   */
  public function testHeaderNamesTheCreatorNotTheAssignee(): void {
    $owner = $this->createUser([], 'Ada Lovelace');
    $assignee = $this->createUser([], 'Grace Hopper');
    self::assertInstanceOf(UserInterface::class, $owner);
    self::assertInstanceOf(UserInterface::class, $assignee);
    $ticket = $this->createTicket([
      'owner_user_id' => $owner->id(),
      'assignee_user_id' => $assignee->id(),
    ]);

    $description = $this->headerDescription($ticket);

    self::assertStringNotContainsString('Grace Hopper', $description);
    self::assertStringContainsString('created by Ada Lovelace', $description);
  }

  /**
   * The sub-line leads with the ticket's state as a large pill, by its label.
   */
  public function testSublineLeadsWithTheStateBadge(): void {
    $ticket = $this->createTicket();
    $element = BbTicketDetailHeaderSource::sublineElement($ticket);
    $first = array_values(array_filter($element, static fn (mixed $part): bool => is_array($part) && isset($part['#component'])))[0];

    self::assertSame('bb_theme:badge', $first['#component']);
    $state = (string) $ticket->getState()->getLabel();
    self::assertNotSame('', $state);
    self::assertSame($state, $first['#props']['label']);
    self::assertSame('lg', $first['#props']['size']);
    self::assertSame('status-prepare', $first['#props']['icon'], 'A new ticket is in the prepare phase.');
    self::assertSame(0, strpos($this->headerDescription($ticket), $state), 'The sub-line starts with the state.');
    self::assertStringNotContainsString('bb_work', $this->headerDescription($ticket));
  }

  /**
   * The status line names the ticket's type as text, capitalised.
   */
  public function testSublineNamesTheTypeCapitalised(): void {
    $term = $this->container->get('entity_type.manager')->getStorage('bb_term')
      ->create(['vid' => 'type', 'name' => 'feature']);
    $term->save();
    $ticket = $this->createTicket(['ticket_type' => $term->id()]);

    $badges = array_values(array_filter(
      BbTicketDetailHeaderSource::sublineElement($ticket),
      static fn (mixed $part): bool => is_array($part)
        && ($part['#component'] ?? '') === 'bb_theme:badge',
    ));

    self::assertCount(0, array_filter($badges, static fn (array $badge): bool => $badge['#props']['label'] === 'Feature'), 'a text part, not a badge');
    self::assertStringContainsString(' · Feature', BbTicketDetailHeaderSource::subline($ticket));
  }

  /**
   * The creator's age follows their name, relative, with the date on hover.
   */
  public function testSublineCarriesCreatorAndAge(): void {
    $owner = $this->createUser([], 'Ada Lovelace');
    self::assertInstanceOf(UserInterface::class, $owner);
    // A day over three weeks, so a daylight-saving shift cannot make it two.
    $created = $this->container->get('datetime.time')->getRequestTime() - 22 * 86400;
    $ticket = $this->createTicket([
      'owner_user_id' => $owner->id(),
      'created' => $created,
    ]);

    self::assertStringContainsString('created by Ada Lovelace · 3 weeks ago', $this->headerDescription($ticket));

    $element = BbTicketDetailHeaderSource::sublineElement($ticket);
    $times = array_values(array_filter($element, static fn (array $part): bool => ($part['#component'] ?? '') === 'bb_theme:time'));
    self::assertCount(1, $times);
    self::assertSame('3 weeks ago', $times[0]['#props']['label']);
    self::assertSame(
      $this->container->get('date.formatter')->format($created, 'custom', 'D, j M Y, H:i T'),
      $times[0]['#props']['title'],
    );
    self::assertGreaterThan(0, $element['#cache']['max-age']);
    self::assertNotSame(Cache::PERMANENT, $element['#cache']['max-age']);
  }

  /**
   * The claiming runner is an inspector row, not part of the sub-line.
   */
  public function testSublineLeavesTheRunnerToTheInspector(): void {
    $owner = $this->createUser([], 'Ada Lovelace');
    self::assertInstanceOf(UserInterface::class, $owner);
    $conductor = $this->container->get('entity_type.manager')->getStorage('bb_conductor')->create([
      'conductor_id' => 'cw-framework',
      'label' => 'cw · framework',
      'owner_user_id' => $owner->id(),
      'status' => 'online',
    ]);
    $conductor->save();
    $ticket = $this->createTicket([
      'owner_user_id' => $owner->id(),
      'conductor_id' => $conductor->id(),
    ]);

    $element = BbTicketDetailHeaderSource::sublineElement($ticket);
    $badges = array_values(array_filter($element, static fn (mixed $part): bool => is_array($part) && ($part['#component'] ?? '') === 'bb_theme:badge'));
    self::assertNotContains('cw · framework', array_map(static fn (array $badge): string => $badge['#props']['label'], $badges));
    self::assertStringNotContainsString('cw · framework', $this->headerDescription($ticket));
    self::assertNotSame(Cache::PERMANENT, $element['#cache']['max-age']);
  }

  /**
   * A frozen ticket names that stall on the sub-line, without its age.
   *
   * The age belongs to the stall badge, which renders it as a time element
   * with the exact date; plain text here would lose that.
   */
  public function testHeaderNamesTheFrozenStall(): void {
    $ticket = $this->createTicket();
    $ticket->setFrozen(TRUE)->save();
    $reloaded = $this->container->get('entity_type.manager')
      ->getStorage('bb_ticket')
      ->load($ticket->id());
    self::assertInstanceOf(BbTicketInterface::class, $reloaded);

    $description = $this->headerDescription($reloaded);

    self::assertStringEndsWith('· frozen', $description);
    $flags = array_values(array_filter(
      BbTicketDetailHeaderSource::sublineElement($reloaded),
      static fn (mixed $part): bool => is_array($part) && ($part['#props']['label'] ?? '') === 'frozen',
    ));
    self::assertTrue($flags[0]['#props']['outlined']);
    self::assertSame('snowflake', $flags[0]['#props']['icon']);
  }

  /**
   * An unassigned ticket omits the assignee part with no stray separator.
   */
  public function testHeaderOmitsTheAssigneePartWhenUnassigned(): void {
    $owner = $this->createUser([], 'Ada Lovelace');
    self::assertInstanceOf(UserInterface::class, $owner);
    $ticket = $this->createTicket([
      'owner_user_id' => $owner->id(),
      'assignee_user_id' => NULL,
    ]);

    $description = $this->headerDescription($ticket);

    self::assertStringContainsString('created by Ada Lovelace', $description);
    self::assertStringNotContainsString('assigned to', $description);
    self::assertStringNotContainsString(' ·  · ', $description);
  }

  /**
   * The creator shows once even when they are the assignee too.
   */
  public function testHeaderShowsBothPartsWhenOwnerAndAssigneeAreTheSameUser(): void {
    $user = $this->createUser([], 'Ada Lovelace');
    self::assertInstanceOf(UserInterface::class, $user);
    $ticket = $this->createTicket([
      'owner_user_id' => $user->id(),
      'assignee_user_id' => $user->id(),
    ]);

    $description = $this->headerDescription($ticket);

    self::assertStringNotContainsString('assigned to', $description);
    self::assertStringContainsString('created by Ada Lovelace', $description);
  }

  /**
   * A running run pulses green beside the state: "Run running · 12 min".
   */
  public function testRunningRunPulses(): void {
    $ticket = $this->ticketWithRun('working', 'running', 720);

    $badge = $this->runBadge($ticket);
    self::assertSame('Run running', $badge['label']);
    self::assertSame('12 min', $badge['suffix']);
    self::assertTrue($badge['pulse']);
    self::assertTrue($badge['dot']);
  }

  /**
   * A run problem is a static red badge in its own words, never "Run running".
   */
  public function testRunProblemsNameThemselvesInRed(): void {
    foreach ([
      'run_stalled' => 'Run stalled 8 h',
      'conductor_offline' => 'Runner offline',
      'run_failed' => 'Run failed',
    ] as $reason => $label) {
      $ticket = $this->ticketWithRun('working', 'running', 600);
      $this->setHealthReason($ticket, $reason, 8 * 3600);
      $ticket = $this->container->get('entity_type.manager')->getStorage('bb_ticket')->load($ticket->id());
      self::assertInstanceOf(BbTicketInterface::class, $ticket);

      $badge = $this->runBadge($ticket);
      self::assertSame($label, $badge['label'], $reason);
      self::assertSame('wait', $badge['tone'], $reason);
      self::assertArrayNotHasKey('pulse', $badge, $reason);
      self::assertStringNotContainsString('Run running', $this->headerDescription($ticket), $reason);
    }
  }

  /**
   * A review ticket whose runner is healthy and idle carries no run badge.
   */
  public function testReviewWithHealthyRunnerHasNoRunBadge(): void {
    $ticket = $this->ticketWithRun('review', 'done', 3600);

    self::assertNull($this->runBadge($ticket));
    self::assertStringNotContainsString('Run done', $this->headerDescription($ticket));
  }

  /**
   * A ticket in the given state with one run, as a run administrator reads it.
   *
   * @param string $state
   *   The ticket state.
   * @param string $run_state
   *   The run state.
   * @param int $age
   *   Seconds since the run was created.
   */
  private function ticketWithRun(string $state, string $run_state, int $age): BbTicketInterface {
    $viewer = $this->createUser(['administer bakers']);
    self::assertInstanceOf(UserInterface::class, $viewer);
    $this->container->get('current_user')->setAccount($viewer);
    $ticket = $this->createTicket(['state' => $state]);
    $this->container->get('entity_type.manager')->getStorage('bb_run')->create([
      'ticket_id' => $ticket->id(),
      'state' => $run_state,
      'created' => $this->container->get('datetime.time')->getRequestTime() - $age,
    ])->save();
    return $ticket;
  }

  /**
   * Stores a health reason as the health check would, without re-evaluating.
   */
  private function setHealthReason(BbTicketInterface $ticket, string $reason, int $age): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_ticket');
    self::assertInstanceOf(SqlContentEntityStorage::class, $storage);
    $this->container->get('database')->update($storage->getDataTable() ?: $storage->getBaseTable())
      ->fields([
        'health' => 'critical',
        'health_reason' => $reason,
        'health_moved' => $this->container->get('datetime.time')->getRequestTime() - $age,
      ])
      ->condition('id', $ticket->id())
      ->execute();
    $storage->resetCache([$ticket->id()]);
  }

  /**
   * The props of the sub-line's run badge, NULL without one.
   *
   * @return array<string, mixed>|null
   *   The badge props.
   */
  private function runBadge(BbTicketInterface $ticket): ?array {
    foreach (BbTicketDetailHeaderSource::sublineElement($ticket) as $part) {
      if (is_array($part) && ($part['#props']['run'] ?? FALSE) === TRUE) {
        return $part['#props'];
      }
    }
    return NULL;
  }

  /**
   * The rendered subline under the shell's page-header island.
   *
   * `BbTicketDetailHeaderSource::subline()` is the actual boundary now: the
   * source's own `getPropValue()` builds the `summary-band` component
   * (`flow`/`summary`/`links` slots), and the project/workflow/assignee/owner/
   * conductor sentence moved to the shell's page-header island, which calls
   * this static method directly. Asserting on it is still asserting on the
   * rendered value, not on configuration.
   */
  private function headerDescription(BbTicketInterface $ticket): string {
    return BbTicketDetailHeaderSource::subline($ticket);
  }

}
