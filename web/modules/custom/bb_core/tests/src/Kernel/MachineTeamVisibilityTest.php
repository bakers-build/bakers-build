<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Database\Database;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\bb_core\Access\MachineVisibilityInterface;
use Drupal\bb_core\Conductor\ActivitySwitch;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\jsonapi\Access\TemporaryQueryGuard;
use Drupal\jsonapi\Query\Filter;
use Drupal\og\Og;
use Drupal\og\OgMembershipInterface;
use Drupal\ui_patterns\SourcePluginBase;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A bot's machine is visible to the developers of the bot's teams.
 *
 * A developer is a human, active account with a team seat that is not
 * Reporter-only and a Contributor or Admin rank in the team's workspace.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class MachineTeamVisibilityTest extends KernelTestBase {

  use OgScopeFixtureTrait;
  use ProjectsViewTestTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'serialization', 'options', 'image', 'file',
    'text', 'link', 'filter', 'markdown_easy', 'field', 'state_machine', 'entity', 'og',
    'consumers', 'simple_oauth', 'views', 'island', 'bb_core', 'bb_api_key',
    'jsonapi', 'tool', 'better_exposed_filters', 'ui_patterns', 'ui_patterns_views',
    'ui_patterns_field', 'ui_patterns_field_formatters',
    'display_builder', 'display_builder_views', 'display_builder_entity_view',
  ];

  /**
   * The workspace every fixture lives in.
   */
  private ContentEntityInterface $workspace;

  /**
   * The bot's team.
   */
  private ContentEntityInterface $team;

  /**
   * The bot-owned machine.
   */
  private BbMachineInterface $botMachine;

  /**
   * The human-owned machine.
   */
  private BbMachineInterface $humanMachine;

  /**
   * Fixture accounts by name.
   *
   * @var array<string, \Drupal\user\UserInterface>
   */
  private array $accounts = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_workspace', 'bb_group', 'bb_team',
      'bb_project', 'bb_ticket', 'bb_machine', 'bb_conductor', 'consumer', 'oauth2_token',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user']);
    $this->installOgScopeFixture();
    // The team Reporter role ships with bb_api_key.
    $this->installConfig(['bb_api_key']);
    // Uid 1 bypasses every check, so it stays out of the fixture accounts.
    User::create(['name' => 'root', 'status' => 1])->save();

    $this->workspace = $this->create('bb_workspace', ['name' => 'Acme', 'slug' => 'acme']);
    $this->team = $this->create('bb_team', ['name' => 'Core', 'workspace_id' => $this->workspace->id()]);

    $bot = $this->bot('bot');
    $this->addMembership($this->workspace, $bot, ['contributor']);
    $this->addMembership($this->team, $bot);

    $seats = [
      'dev' => [['contributor'], []],
      'lead' => [['lead'], ['lead']],
      'reporter' => [['contributor'], ['reporter']],
      'leadreporter' => [['contributor'], ['lead', 'reporter']],
      'guest' => [['guest'], []],
    ];
    foreach ($seats as $name => [$rank, $team_roles]) {
      $account = $this->human($name);
      $this->addMembership($this->workspace, $account, $rank);
      $this->addMembership($this->team, $account, $team_roles);
    }

    $bot2 = $this->bot('bot2');
    $this->addMembership($this->workspace, $bot2, ['contributor']);
    $this->addMembership($this->team, $bot2);

    $outsider = $this->human('outsider');
    $this->addMembership($this->workspace, $outsider, ['contributor']);

    $blocked = $this->human('blocked');
    $this->addMembership($this->workspace, $blocked, ['contributor']);
    $this->addMembership($this->team, $blocked);
    $blocked->block()->save();

    $this->human('owner');

    $this->botMachine = $this->machine('bot-box', $bot);
    $this->humanMachine = $this->machine('human-box', $this->accounts['owner']);
  }

  /**
   * T1, T5: developers of the bot's team list the bot's machine.
   */
  public function testDevelopersListTheBotsMachine(): void {
    foreach (['dev', 'lead', 'leadreporter'] as $name) {
      self::assertContains((int) $this->botMachine->id(), $this->visibility()->machineIds($this->accounts[$name]), $name);
    }
  }

  /**
   * T2, T3, T5: the bot's machine is seen by the bot and its developers.
   */
  public function testViewersAreTheBotAndItsDevelopers(): void {
    self::assertSame($this->ids(['bot', 'dev', 'lead', 'leadreporter']), $this->visibility()->viewerIds($this->botMachine));
    foreach (['reporter', 'guest', 'bot2', 'outsider', 'blocked'] as $name) {
      self::assertNotContains((int) $this->botMachine->id(), $this->visibility()->machineIds($this->accounts[$name]), $name);
    }
  }

  /**
   * T4: a human-owned machine is its owner's alone.
   */
  public function testHumanMachineKeepsTheOwnerRule(): void {
    self::assertSame($this->ids(['owner']), $this->visibility()->viewerIds($this->humanMachine));
    self::assertFalse($this->humanMachine->access('view', $this->accounts['dev']));
    self::assertSame([(int) $this->humanMachine->id()], $this->visibility()->machineIds($this->accounts['owner']));
  }

  /**
   * The private-network opt-in shows a machine to nobody else.
   */
  public function testNetworkOptInKeepsTheOwnerRule(): void {
    $own = $this->machine('dev-box', $this->accounts['dev']);
    $own->set('vpn_opt_in', TRUE)->save();

    self::assertSame($this->ids(['dev']), $this->visibility()->viewerIds($own));
    self::assertSame([(int) $this->botMachine->id(), (int) $own->id()], $this->visibility()->machineIds($this->accounts['dev']));
    foreach (['lead', 'bot', 'bot2'] as $name) {
      self::assertFalse($own->access('view', $this->accounts[$name]), $name);
      self::assertNotContains((int) $own->id(), $this->visibility()->machineIds($this->accounts[$name]), $name);
    }
  }

  /**
   * T6: service and entity access agree for every account.
   */
  public function testServiceAgreesWithEntityAccess(): void {
    $viewers = $this->visibility()->viewerIds($this->botMachine);
    foreach ($this->accounts as $name => $account) {
      $sees = in_array((int) $account->id(), $viewers, TRUE);
      self::assertSame($sees, $this->visibility()->canView($this->botMachine, $account), $name);
      self::assertSame($sees, $this->botMachine->access('view', $account), $name);
    }
  }

  /**
   * T7, T8: a developer may view, not change, the bot's machine.
   */
  public function testDeveloperViewsButCannotChange(): void {
    $result = $this->botMachine->access('view', $this->accounts['dev'], TRUE);
    self::assertTrue($result->isAllowed());
    self::assertInstanceOf(AccessResult::class, $result);
    self::assertContains('og_membership_list', $result->getCacheTags());
    self::assertContains('user', $result->getCacheContexts());
    self::assertFalse($this->botMachine->access('update', $this->accounts['dev']));
    self::assertFalse($this->botMachine->access('delete', $this->accounts['dev']));
  }

  /**
   * An admin of the account's workspace sets its machine's SSH user only.
   *
   * With or without a team seat; nobody else does, the account included.
   */
  public function testWorkspaceAdminSetsOnlyTheSshUserOfTheBotsMachine(): void {
    $seatless = $this->human('seatless');
    $this->addMembership($this->workspace, $seatless, ['lead']);
    $foreign = $this->human('foreign');
    $this->addMembership($this->create('bb_workspace', ['name' => 'Other', 'slug' => 'other']), $foreign, ['lead']);
    $this->container->get('entity_type.manager')->getStorage('user_role')
      ->create(['id' => 'site_admin', 'label' => 'Admin', 'permissions' => ['administer bakers']])->save();
    $this->human('siteadmin')->addRole('site_admin')->save();

    foreach (['lead', 'seatless'] as $name) {
      $account = $this->accounts[$name];
      self::assertTrue($this->botMachine->access('update', $account), $name);
      self::assertTrue($this->botMachine->get('ssh_user')->access('edit', $account), $name);
      self::assertFalse($this->botMachine->access('delete', $account), $name);
      foreach (['name', 'max_parallel', 'assignment', 'vpn_opt_in', 'owner_user_id', 'host_key'] as $field) {
        self::assertFalse($this->botMachine->get($field)->access('edit', $account), "$name $field");
      }
      self::assertFalse($this->humanMachine->access('update', $account), $name);
      self::assertFalse($this->humanMachine->get('ssh_user')->access('edit', $account), $name);
    }
    foreach (['dev', 'reporter', 'guest', 'outsider', 'bot', 'bot2', 'foreign', 'siteadmin'] as $name) {
      self::assertFalse($this->botMachine->get('ssh_user')->access('edit', $this->accounts[$name]), $name);
    }
    foreach (['dev', 'bot2', 'foreign'] as $name) {
      self::assertFalse($this->botMachine->access('update', $this->accounts[$name]), $name);
    }
    // Probe: the account keeps the other settings of its machine.
    self::assertTrue($this->botMachine->get('name')->access('edit', $this->accounts['bot']));
  }

  /**
   * The owner and the workspace admins disable a bot's entries, nobody else.
   *
   * An admin needs no team seat. A runner's update stays closed to them: it
   * would open its label and states, also over JSON:API.
   */
  public function testOwnerAndWorkspaceAdminsDisableTheBotsEntries(): void {
    $this->addMembership($this->workspace, $this->human('seatless'), ['lead']);
    $this->addMembership($this->create('bb_workspace', ['name' => 'Other', 'slug' => 'other']), $this->human('foreign'), ['lead']);
    $this->addMembership($this->workspace, $this->accounts['owner'], ['contributor']);
    [$bot_runner, $human_runner] = $this->runners();

    foreach (['bot', 'lead', 'seatless'] as $name) {
      self::assertTrue($this->botMachine->access('disable', $this->accounts[$name]), "$name machine");
      self::assertTrue($bot_runner->access('disable', $this->accounts[$name]), "$name runner");
      self::assertFalse($this->botMachine->get('active')->access('edit', $this->accounts[$name]), "$name writes the field");
    }
    foreach (['lead', 'seatless'] as $name) {
      self::assertFalse($bot_runner->access('update', $this->accounts[$name]), "$name updates the runner");
      self::assertFalse($bot_runner->access('delete', $this->accounts[$name]), "$name deletes the runner");
    }
    foreach (['dev', 'reporter', 'guest', 'outsider', 'bot2', 'foreign', 'owner'] as $name) {
      self::assertFalse($this->botMachine->access('disable', $this->accounts[$name]), "$name machine");
      self::assertFalse($bot_runner->access('disable', $this->accounts[$name]), "$name runner");
    }

    self::assertTrue($human_runner->access('disable', $this->accounts['owner']));
    self::assertTrue($this->humanMachine->access('disable', $this->accounts['owner']));
    foreach (['lead', 'seatless', 'dev', 'bot'] as $name) {
      self::assertFalse($this->humanMachine->access('disable', $this->accounts[$name]), "$name human machine");
      self::assertFalse($human_runner->access('disable', $this->accounts[$name]), "$name human runner");
    }
  }

  /**
   * The switch writes for the owner and the admins, and names who may.
   */
  public function testSwitchRefusesEveryoneElse(): void {
    $switch = $this->container->get(ActivitySwitch::class);
    $stored = function (ContentEntityInterface $entry): bool {
      $fresh = $this->container->get('entity_type.manager')->getStorage($entry->getEntityTypeId())->loadUnchanged($entry->id());
      self::assertInstanceOf(EntityPublishedInterface::class, $fresh);
      return $fresh->isPublished();
    };
    foreach ([$this->botMachine, $this->runners()[0]] as $entry) {
      self::assertTrue($entry instanceof BbMachineInterface || $entry instanceof BbConductorInterface);
      foreach (['dev', 'reporter', 'outsider', 'owner'] as $name) {
        try {
          $switch->set($entry, FALSE, $this->accounts[$name]);
          self::fail("$name disabled it.");
        }
        catch (\InvalidArgumentException $refusal) {
          self::assertStringContainsString('only the owner, or an admin of the workspace of the service account that owns it', $refusal->getMessage());
        }
        self::assertTrue($stored($entry));
      }
      foreach (['lead' => FALSE, 'bot' => TRUE] as $name => $active) {
        $switch->set($entry, $active, $this->accounts[$name]);
        self::assertSame($active, $stored($entry));
      }
    }
  }

  /**
   * Settings offer an admin Disable without Delete; off, the page has Enable.
   */
  public function testAdminIsOfferedTheMachineSwitch(): void {
    $this->container->get('current_user')->setAccount($this->accounts['lead']);
    $danger = $this->container->get('entity.form_builder')->getForm($this->botMachine, 'settings')['danger_zone'] ?? NULL;
    self::assertIsArray($danger);
    self::assertSame('Disable machine', (string) $danger['#props']['title']);
    self::assertSame($this->botMachine->toUrl('disable-form')->toString(), $danger['#slots']['action']['#props']['href']);
    self::assertArrayNotHasKey('actions', $danger['#slots'], 'No Delete beside it.');
    self::assertArrayNotHasKey('activity', $this->machineActions());

    $this->botMachine->setUnpublished()->save();
    self::assertSame('Enable machine', $this->machineActions()['activity']['#props']['label']);
    self::assertArrayNotHasKey('danger_zone', $this->container->get('entity.form_builder')->getForm($this->botMachine, 'settings'));
    $this->container->get('current_user')->setAccount($this->accounts['dev']);
    self::assertArrayNotHasKey('activity', $this->machineActions());
  }

  /**
   * The actions on the bot's machine page for the current user.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function machineActions(): array {
    $schema = $this->container->get('plugin.manager.ui_patterns_prop_type')->getDefinition('slot')['schema'];
    $source = $this->container->get('plugin.manager.ui_patterns_source')->createInstance(
      'bb_machine_actions',
      SourcePluginBase::buildConfiguration('footer', $schema, ['source' => []], []),
    );
    self::assertInstanceOf(SourcePluginBase::class, $source);
    $source->setContextValue('entity', $this->botMachine);
    return $source->getPropValue();
  }

  /**
   * An admin without a team seat views a bot's machine, but gains no SSH reach.
   */
  public function testAdminWithoutSeatViewsTheBotsMachine(): void {
    $seatless = $this->human('seatless');
    $this->addMembership($this->workspace, $seatless, ['lead']);
    $machine = (int) $this->botMachine->id();

    self::assertTrue($this->botMachine->access('view', $seatless));
    self::assertSame([$machine], $this->queryAs('seatless'));
    self::assertSame([$machine], $this->jsonApiReadAs('seatless', 'bb_machine', 'name', ['bot-box', 'human-box']));
    self::assertNotContains((int) $seatless->id(), $this->visibility()->viewerIds($this->botMachine));
    self::assertNotContains($machine, $this->visibility()->syncMachineIds($seatless));
  }

  /**
   * Who sees an enabled entry sees it disabled, in every kind of read.
   */
  public function testDisabledEntriesStayVisible(): void {
    $this->installShippedView('views.view.machines');
    $runners = $this->runners();
    $read = function () use ($runners): array {
      $seen = [];
      foreach (['dev', 'lead', 'reporter', 'outsider', 'bot'] as $name) {
        $account = $this->accounts[$name];
        $this->container->get('account_switcher')->switchTo($account);
        $listed = $this->viewResultIds('machines');
        $queried = $this->container->get('entity_type.manager')->getStorage('bb_conductor')->getQuery()
          ->accessCheck(TRUE)->sort('id')->execute();
        $this->container->get('account_switcher')->switchBack();
        $seen[$name] = [
          'machine' => $this->botMachine->access('view', $account),
          'machine query' => $this->queryAs($name),
          'machine view' => $listed,
          'machine json' => $this->jsonApiReadAs($name, 'bb_machine', 'name', ['bot-box', 'human-box']),
          'runners' => array_map(static fn (ContentEntityInterface $runner): bool => $runner->access('view', $account), $runners),
          'runner query' => array_values($queried),
          'runner json' => $this->jsonApiReadAs($name, 'bb_conductor', 'label', ['runner-bot-box', 'runner-human-box']),
        ];
      }
      return $seen;
    };
    $enabled = $read();
    self::assertTrue($enabled['dev']['machine'], 'Probe: a developer sees the machine.');
    self::assertCount(2, $enabled['reporter']['runner json'], 'Probe: a reporter reads the runners.');

    foreach ([$this->botMachine, ...$runners] as $entry) {
      $entry->set('active', FALSE)->save();
    }
    self::assertSame($enabled, $read());
  }

  /**
   * T9, T10: the access-checked query returns the bot's machine to developers.
   */
  public function testQueryReturnsTheBotsMachineToDevelopersOnly(): void {
    self::assertContains((int) $this->botMachine->id(), $this->queryAs('dev'));
    foreach (['reporter', 'guest', 'outsider'] as $name) {
      self::assertSame([], $this->queryAs($name), $name);
    }
    self::assertSame([(int) $this->humanMachine->id()], $this->queryAs('owner'));
  }

  /**
   * T11: losing the seat, the bot's seat or the rank ends visibility at once.
   */
  public function testMembershipChangesTakeEffectAtOnce(): void {
    $dev = $this->accounts['dev'];
    self::assertTrue($this->botMachine->access('view', $dev));

    $this->seat($this->team, $dev)->delete();
    self::assertFalse($this->botMachine->access('view', $dev));
    self::assertNotContains((int) $this->botMachine->id(), $this->queryAs('dev'));

    $this->addMembership($this->team, $dev);
    self::assertTrue($this->botMachine->access('view', $dev));
    $this->seat($this->team, $this->accounts['bot'])->delete();
    self::assertFalse($this->botMachine->access('view', $dev));
    self::assertSame($this->ids(['bot']), $this->visibility()->viewerIds($this->botMachine));

    $this->addMembership($this->team, $this->accounts['bot']);
    self::assertTrue($this->botMachine->access('view', $dev));
    $this->addMembership($this->workspace, $dev, ['guest']);
    self::assertFalse($this->botMachine->access('view', $dev));
  }

  /**
   * T12: a JSON:API filtered read lists the bot's machine and the own one.
   *
   * The `id IN` team condition is unmappable by the entity module, so without
   * bb_core's filter grant every filtered read is empty, own machines too.
   */
  public function testJsonApiFilteredReadReturnsTheBotsMachine(): void {
    $own = $this->machine('dev-box', $this->accounts['dev']);
    $names = ['bot-box', 'dev-box', 'human-box'];
    self::assertSame([(int) $this->botMachine->id(), (int) $own->id()], $this->jsonApiReadAs('dev', 'bb_machine', 'name', $names));
    foreach (['reporter', 'outsider'] as $name) {
      self::assertSame([], $this->jsonApiReadAs($name, 'bb_machine', 'name', $names), $name);
    }
  }

  /**
   * T15: a filter through a runner's machine link cannot probe hidden machines.
   *
   * A Reporter reads the project's runners, but a filter on fields of a machine
   * it cannot view matches nothing; a developer reaches the bot's runner, never
   * the human's.
   */
  public function testFilterThroughTheMachineLinkKeepsMachineAccess(): void {
    $runners = array_map(static fn (ContentEntityInterface $runner): int => (int) $runner->id(), $this->runners());
    $hosts = ['host-bot-box', 'host-human-box'];
    foreach (['dev', 'reporter'] as $name) {
      // Probe: the account reads both runners, so an empty result below is the
      // machine's access, not the runner's.
      $labels = ['runner-bot-box', 'runner-human-box'];
      self::assertSame($runners, $this->jsonApiReadAs($name, 'bb_conductor', 'label', $labels), $name);
    }
    self::assertSame([$runners[0]], $this->jsonApiReadAs('dev', 'bb_conductor', 'machine.host_key', $hosts));
    self::assertSame([], $this->jsonApiReadAs('reporter', 'bb_conductor', 'machine.host_key', $hosts));
  }

  /**
   * T13: the shipped machines View lists the bot's machine to developers.
   *
   * The default display has no argument, so query access alone bounds it;
   * `user_list` also validates the URL account, which is out of scope.
   */
  public function testMachinesViewListsTheBotsMachine(): void {
    $this->installShippedView('views.view.machines');
    foreach (['dev' => [(string) $this->botMachine->id()], 'reporter' => []] as $name => $expected) {
      $this->container->get('account_switcher')->switchTo($this->accounts[$name]);
      self::assertSame($expected, $this->viewResultIds('machines'), $name);
      $this->container->get('account_switcher')->switchBack();
    }
  }

  /**
   * The team tab lists the service accounts' machines of this team only.
   */
  public function testTeamTabListsTheMachinesOfItsServiceAccounts(): void {
    $this->installTeamTab();
    $other = $this->create('bb_team', ['name' => 'Other', 'workspace_id' => $this->workspace->id()]);
    $elsewhere = $this->bot('elsewhere');
    $this->addMembership($this->workspace, $elsewhere, ['contributor']);
    $this->addMembership($other, $elsewhere);
    $this->addMembership($other, $this->accounts['dev']);
    $other_box = $this->machine('other-box', $elsewhere);
    // A member's own machine never appears, opted in or not.
    $own = $this->machine('dev-box', $this->accounts['dev']);
    self::assertSame([(string) $this->botMachine->id()], $this->teamTabAs('dev', $this->team));
    $own->set('vpn_opt_in', TRUE)->save();
    self::assertSame([(string) $this->botMachine->id()], $this->teamTabAs('dev', $this->team));
    self::assertSame([(string) $other_box->id()], $this->teamTabAs('dev', $other));

    // An account in two teams: its machine is listed in both.
    $this->addMembership($other, $this->accounts['bot']);
    self::assertSame([(string) $this->botMachine->id()], $this->teamTabAs('dev', $this->team));
    self::assertSame(
      [(string) $this->botMachine->id(), (string) $other_box->id()],
      $this->teamTabAs('dev', $other),
    );
  }

  /**
   * Who sees no machine gets one text, whether hidden machines exist or not.
   */
  public function testTeamTabHidesThatHiddenMachinesExist(): void {
    $this->installTeamTab();
    $empty = $this->create('bb_team', ['name' => 'Empty', 'workspace_id' => $this->workspace->id()]);
    $this->addMembership($empty, $this->accounts['reporter'], ['reporter']);

    foreach ([$this->team, $empty] as $team) {
      $html = $this->renderTeamTabAs('reporter', $team);
      self::assertStringContainsString('This team has no machines that you can see.', $html);
      self::assertStringNotContainsString('data-list-item', $html);
      self::assertStringNotContainsString('bot-box', $html);
    }
  }

  /**
   * With caches on, each visitor gets their own rows, also after a seat ends.
   */
  public function testTeamTabCacheKeepsVisitorsAndSeatsApart(): void {
    $this->installTeamTab();
    $lists = fn (string $name): bool => str_contains($this->renderTeamTabAs($name, $this->team), 'bot-box');

    self::assertTrue($lists('dev'));
    self::assertFalse($lists('reporter'));
    self::assertTrue($lists('lead'));
    self::assertTrue($lists('dev'));

    // Another shared team still grants the view after the seat here ends.
    $other = $this->create('bb_team', ['name' => 'Other', 'workspace_id' => $this->workspace->id()]);
    $this->addMembership($other, $this->accounts['bot']);
    $this->addMembership($other, $this->accounts['dev']);
    $this->seat($this->team, $this->accounts['dev'])->delete();
    self::assertTrue($lists('dev'), 'The other shared team still grants the row.');
    $this->seat($other, $this->accounts['dev'])->delete();
    self::assertFalse($lists('dev'), 'No shared team is left.');

    self::assertTrue($lists('lead'));
    $this->seat($this->team, $this->accounts['bot'])->delete();
    self::assertFalse($lists('lead'), 'The service account left this team.');
  }

  /**
   * A team row shows what the machine is, whose, how busy and how to reach it.
   */
  public function testTeamRowShowsStatusCapacityAndSshCommand(): void {
    $this->installTeamTab();
    $twin = $this->machine('bot-box', $this->accounts['bot'], 'host-twin');
    $this->botMachine->set('max_parallel', 4)->set('direct_url', 'ssh://coder@100.64.0.10:2222')->set('vpn_joined', TRUE)->save();
    $twin->set('direct_url', 'https://example.com/connect')->save();
    $project = $this->create('bb_project', [
      'name' => 'Shop',
      'workspace_id' => $this->workspace->id(),
      'teams' => [$this->team->id()],
    ]);
    foreach (['online', 'offline'] as $status) {
      $this->create('bb_conductor', [
        'conductor_id' => "runner-$status",
        'label' => "runner-$status",
        'project_id' => $project->id(),
        'machine' => $this->botMachine->id(),
        'owner_user_id' => $this->accounts['bot']->id(),
        'status' => $status,
      ]);
    }
    $this->create('bb_ticket', [
      'title' => 'Holds a place',
      'project_id' => $project->id(),
      'place_machine' => $this->botMachine->id(),
    ]);

    Database::startLog('team-tab');
    $rows = (new Crawler($this->renderTeamTabAs('dev', $this->team)))->filter('li[data-list-item]');
    $status_queries = array_filter(
      Database::getLog('team-tab'),
      static fn (array $entry): bool => str_contains($entry['query'], 'bb_conductor') && str_contains($entry['query'], 'GROUP BY')
        && in_array('online', $entry['args'], TRUE),
    );
    self::assertCount(1, $status_queries, 'One status query serves the page.');
    self::assertCount(2, $rows);

    $machine = $rows->eq(0);
    self::assertSame('Online', trim($machine->filter('[data-cell="runner_status"]')->text()));
    self::assertStringContainsString('bot', $machine->filter('[data-cell="owner_user_id"]')->text());
    self::assertStringContainsString('host-bot-box', $machine->filter('[data-cell="host_key"]')->text());
    self::assertSame('4 places', $machine->filter('[data-cell="max_parallel"] [title]')->attr('title'));
    self::assertSame('1 ticket taken', $machine->filter('[data-cell="tickets_taken"] [title]')->attr('title'));
    self::assertSame(
      ['ssh -p 2222 coder@100.64.0.10', 'ssh bakers@bb-host-bot-box'],
      $machine->filter('[data-cell="ssh_command"] code')->each(static fn (Crawler $code): string => $code->text()),
    );
    self::assertStringContainsString('Only in the private network.', $machine->filter('[data-cell="ssh_command"]')->text());
    self::assertStringEndsWith(
      '/machine/' . $this->botMachine->id(),
      (string) $machine->filter('[data-list-region="headline"] a')->attr('href'),
    );

    // Same name, same account: the host key tells them apart. Without runners
    // it is offline; an address other than SSH shows no command.
    $other = $rows->eq(1);
    self::assertSame('Offline', trim($other->filter('[data-cell="runner_status"]')->text()));
    self::assertStringContainsString('host-twin', $other->filter('[data-cell="host_key"]')->text());
    self::assertCount(0, $other->filter('[data-cell="ssh_command"]'));

    foreach ($this->container->get('entity_type.manager')->getStorage('bb_conductor')->loadMultiple() as $runner) {
      self::assertInstanceOf(ContentEntityInterface::class, $runner);
      $runner->set('status', 'offline')->save();
    }
    $rows = (new Crawler($this->renderTeamTabAs('dev', $this->team)))->filter('li[data-list-item]');
    self::assertSame('Offline', trim($rows->eq(0)->filter('[data-cell="runner_status"]')->text()));
  }

  /**
   * T14: the machine list tool lists the bot's machine to developers.
   */
  public function testMachineListToolListsTheBotsMachine(): void {
    foreach (['dev' => ['host-bot-box'], 'reporter' => []] as $name => $expected) {
      $this->container->get('current_user')->setAccount($this->accounts[$name]);
      $result = $this->container->get('tool.runner')->run('bakers_machine_list', [])->getFormattedResult();
      self::assertTrue($result->isSuccess(), $name . ': ' . $result->getMessage());
      self::assertSame($expected, array_column($result->getContextValues()['machines'], 'machine_id'), $name);
    }
  }

  /**
   * A service account sees its own machine only, never a team bot's.
   */
  public function testServiceAccountSeesOnlyItsOwnMachine(): void {
    $bot2 = $this->accounts['bot2'];
    $own = $this->machine('bot2-box', $bot2);
    $only_own = [(int) $own->id()];

    self::assertSame($only_own, $this->visibility()->machineIds($bot2));
    self::assertFalse($this->visibility()->canView($this->botMachine, $bot2));
    self::assertFalse($this->botMachine->access('view', $bot2));
    self::assertSame($only_own, $this->queryAs('bot2'));
    self::assertSame($only_own, $this->jsonApiReadAs('bot2', 'bb_machine', 'name', ['bot-box', 'bot2-box', 'human-box']));

    $this->container->get('current_user')->setAccount($bot2);
    $result = $this->container->get('tool.runner')->run('bakers_machine_list', [])->getFormattedResult();
    self::assertTrue($result->isSuccess(), (string) $result->getMessage());
    self::assertSame(['host-bot2-box'], array_column($result->getContextValues()['machines'], 'machine_id'));
  }

  /**
   * One runner on each fixture machine, owned like it.
   *
   * @return array{0: \Drupal\Core\Entity\ContentEntityInterface, 1: \Drupal\Core\Entity\ContentEntityInterface}
   *   The bot's runner and the human's.
   */
  private function runners(): array {
    $project = $this->create('bb_project', [
      'name' => 'Shop',
      'group_id' => $this->create('bb_group', ['name' => 'Shops', 'workspace_id' => $this->workspace->id()])->id(),
      'teams' => [$this->team->id()],
    ]);
    $runner = fn (BbMachineInterface $machine): ContentEntityInterface => $this->create('bb_conductor', [
      'conductor_id' => 'runner-' . $machine->label(),
      'label' => 'runner-' . $machine->label(),
      'project_id' => $project->id(),
      'machine' => $machine->id(),
      'owner_user_id' => $machine->get('owner_user_id')->target_id,
    ]);
    return [$runner($this->botMachine), $runner($this->humanMachine)];
  }

  /**
   * Entity ids a JSON:API collection filtered by `path IN values` returns.
   *
   * Mirrors EntityResource::getCollectionQuery(): the guard applies the
   * filter together with the filter access it requires.
   *
   * @param string $name
   *   The fixture account reading.
   * @param string $entity_type_id
   *   The collection's entity type, also its bundle.
   * @param string $path
   *   The JSON:API filter path.
   * @param list<string> $values
   *   The values the path must match.
   *
   * @return list<int>
   *   The entity ids, ascending.
   */
  private function jsonApiReadAs(string $name, string $entity_type_id, string $path, array $values): array {
    $this->container->get('account_switcher')->switchTo($this->accounts[$name]);
    $resource_type = $this->container->get('jsonapi.resource_type.repository')->get($entity_type_id, $entity_type_id);
    self::assertNotNull($resource_type);
    $filter = Filter::createFromQueryParameter(
      ['named' => ['condition' => ['path' => $path, 'operator' => 'IN', 'value' => $values]]],
      $resource_type,
      $this->container->get('jsonapi.field_resolver'),
    );
    $query = $this->container->get('entity_type.manager')->getStorage($entity_type_id)->getQuery()
      ->accessCheck(TRUE)
      ->sort('id');
    TemporaryQueryGuard::setFieldManager($this->container->get('entity_field.manager'));
    TemporaryQueryGuard::setModuleHandler($this->container->get('module_handler'));
    TemporaryQueryGuard::applyAccessControls($filter, $query, new CacheableMetadata());
    $ids = $query->execute();
    $this->container->get('account_switcher')->switchBack();
    return array_map('intval', array_values($ids));
  }

  /**
   * Installs the shipped machines view with the theme its rows render in.
   */
  private function installTeamTab(): void {
    $this->container->get('theme_installer')->install(['bb_theme']);
    $this->config('system.theme')->set('default', 'bb_theme')->save();
    $this->installShippedView('views.view.machines');
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * The machine ids of a team's Machines tab, for one account.
   *
   * @return array<int, string>
   *   The row ids.
   */
  private function teamTabAs(string $name, ContentEntityInterface $team): array {
    $this->container->get('account_switcher')->switchTo($this->accounts[$name]);
    $ids = $this->viewResultIds('machines', ['acme', (string) $team->id()], 'team_machines');
    $this->container->get('account_switcher')->switchBack();
    return $ids;
  }

  /**
   * A team's Machines tab as one account gets it, caches included.
   */
  private function renderTeamTabAs(string $name, ContentEntityInterface $team): string {
    $this->container->get('account_switcher')->switchTo($this->accounts[$name]);
    $build = [
      '#type' => 'view',
      '#name' => 'machines',
      '#display_id' => 'team_machines',
      '#arguments' => ['acme', (string) $team->id()],
    ];
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->container->get('account_switcher')->switchBack();
    return $html;
  }

  /**
   * The machine visibility service.
   */
  private function visibility(): MachineVisibilityInterface {
    return $this->container->get('bb_core.machine_visibility');
  }

  /**
   * Machine ids an access-checked entity query returns to one account.
   *
   * @return list<int>
   *   The machine ids, ascending.
   */
  private function queryAs(string $name): array {
    $this->container->get('account_switcher')->switchTo($this->accounts[$name]);
    $ids = $this->container->get('entity_type.manager')->getStorage('bb_machine')->getQuery()
      ->accessCheck(TRUE)
      ->sort('id')
      ->execute();
    $this->container->get('account_switcher')->switchBack();
    return array_map('intval', array_values($ids));
  }

  /**
   * The sorted user ids of named fixture accounts.
   *
   * @param list<string> $names
   *   Fixture account names.
   *
   * @return list<int>
   *   The ids, ascending.
   */
  private function ids(array $names): array {
    $ids = array_map(fn (string $name): int => (int) $this->accounts[$name]->id(), $names);
    sort($ids);
    return $ids;
  }

  /**
   * An account's membership in a group.
   */
  private function seat(ContentEntityInterface $group, UserInterface $account): OgMembershipInterface {
    $membership = Og::getMembership($group, $account, OgMembershipInterface::ALL_STATES);
    self::assertNotNull($membership);
    return $membership;
  }

  /**
   * Creates an active human account without site roles.
   */
  private function human(string $name): UserInterface {
    $user = User::create(['name' => $name, 'status' => 1]);
    $user->save();
    return $this->accounts[$name] = $user;
  }

  /**
   * Creates a service account of the fixture workspace.
   */
  private function bot(string $name): UserInterface {
    $user = User::create(['name' => $name, 'status' => 1, 'bb_service_workspace' => $this->workspace->id()]);
    $user->save();
    return $this->accounts[$name] = $user;
  }

  /**
   * Creates a machine owned by an account.
   */
  private function machine(string $name, UserInterface $owner, ?string $host_key = NULL): BbMachineInterface {
    $machine = $this->create('bb_machine', [
      'name' => $name,
      'host_key' => $host_key ?? 'host-' . $name,
      'owner_user_id' => $owner->id(),
    ]);
    self::assertInstanceOf(BbMachineInterface::class, $machine);
    return $machine;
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
