<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Workspace;

use Drupal\KernelTests\KernelTestBase;
use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\bb_core\Entity\BbVocabulary;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\user\UserInterface;
use Drupal\search_api\Entity\Index;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * What a transfer never does, and what it leaves behind.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class WorkspaceTransferGuaranteesTest extends KernelTestBase {

  use WorkspaceTransferFixtureTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'field', 'filter', 'og', 'island', 'ui_patterns',
    'serialization', 'jsonapi', 'jsonapi_resources', 'views', 'markdown_easy',
    'consumers', 'simple_oauth', 'search_api', 'search_api_db',
    'bb_core', 'bb_api_key', 'bb_inbox', 'bb_activity', 'bb_addon',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('search_api_task');
    $this->installSchema('search_api', ['search_api_item']);
    $this->installTransferFixture([
      'consumer', 'oauth2_token', 'bb_activity', 'bb_inbox_message', 'bb_addon', 'bb_notification_setting',
    ]);
    $this->installConfig(['search_api']);
    $this->container->get('config.installer')->installOptionalConfig(NULL, ['module' => 'bb_core']);
  }

  /**
   * A source with a project, labelled tickets, a run and a service account.
   *
   * @return array<string, \Drupal\Core\Entity\ContentEntityInterface>
   *   The created entities, keyed by role.
   */
  private function populate(BbWorkspaceInterface $source, BbWorkspaceInterface $target): array {
    foreach (['type', 'label'] as $vid) {
      if (BbVocabulary::load($vid) === NULL) {
        BbVocabulary::create(['id' => $vid, 'label' => $vid])->save();
      }
    }
    $this->make('bb_term', ['vid' => 'label', 'name' => 'auto', 'workspace_id' => $target->id()]);
    $auto = $this->make('bb_term', ['vid' => 'label', 'name' => 'auto', 'workspace_id' => $source->id()]);
    $review = $this->make('bb_term', ['vid' => 'label', 'name' => 'human-review', 'workspace_id' => $source->id()]);
    $group = $this->make('bb_group', ['name' => 'Clients', 'workspace_id' => $source->id()]);
    $team = $this->make('bb_team', ['name' => 'Bots', 'workspace_id' => $source->id()]);
    $project = $this->make('bb_project', ['name' => 'Shop', 'group_id' => $group->id(), 'teams' => [$team->id()]]);
    $ticket = $this->make('bb_ticket', [
      'title' => 'One',
      'workflow' => 'bb_work',
      'project_id' => $project->id(),
      'labels' => [$auto->id(), $review->id()],
    ]);
    $run = $this->make('bb_run', ['ticket_id' => $ticket->id(), 'state' => 'claimed']);
    $bot = $this->make('user', [
      'name' => 'service-bot',
      'status' => 1,
      ServiceAccountManager::MARKER_FIELD => $source->id(),
    ]);
    self::assertInstanceOf(UserInterface::class, $bot);
    $this->addMembership($source, $bot, ['contributor']);
    $this->addMembership($team, $bot);
    return ['ticket' => $ticket, 'run' => $run, 'project' => $project];
  }

  /**
   * The number of rows of a table.
   */
  private function rows(string $table): int {
    return (int) $this->container->get('database')->select($table)->countQuery()->execute()->fetchField();
  }

  /**
   * No activity, inbox message or run change; labels fire no reaction.
   */
  public function testWritesNoActivityInboxOrRunChange(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $world = $this->populate($source, $target);
    $before = [$this->rows('bb_activity'), $this->rows('bb_inbox_message')];
    $state = $this->reload('bb_run', $world['run']->id())->get('state')->value;
    // Backdated, so any ticket save would show as a newer changed time.
    $changed = 1000000000;
    $this->container->get('database')->update('bb_ticket')->fields(['changed' => $changed])->execute();

    $this->transfer()->transfer($source, $target, $this->owner);

    $this->assertSame($before, [$this->rows('bb_activity'), $this->rows('bb_inbox_message')]);
    $this->assertSame($state, $this->reload('bb_run', $world['run']->id())->get('state')->value);
    $this->assertSame($changed, (int) $this->reload('bb_ticket', $world['ticket']->id())->get('changed')->value, 'The ticket was not saved.');
  }

  /**
   * The emptied source deletes and leaves no profile, addon or membership.
   */
  public function testSourceDeletesCleanly(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $world = $this->populate($source, $target);
    $conductor = $this->make('bb_conductor', ['label' => 'C', 'project_id' => $world['project']->id()]);
    $this->make('bb_addon', [
      'workspace_id' => $source->id(),
      'name' => 'ports',
      'version' => '1.0.0',
      'contract' => 2,
      'definition' => '{"name":"ports","version":"1.0.0","contract":2}',
      'conductors' => [$conductor->id()],
    ]);
    $this->make('bb_profile', ['uid' => $this->owner->id(), 'workspace_id' => $source->id(), 'position' => 'Owner']);

    $this->transfer()->transfer($source, $target, $this->owner);
    // A profile written after the transfer, e.g. by a later visit.
    $other = $this->account('late');
    $this->make('bb_profile', ['uid' => $other->id(), 'workspace_id' => $source->id(), 'position' => 'Late']);
    $this->reload('bb_workspace', $source->id())->delete();

    $database = $this->container->get('database');
    $this->assertNull($this->reloadOrNull('bb_workspace', $source->id()));
    foreach (['bb_profile', 'bb_addon'] as $table) {
      $this->assertSame(0, (int) $database->select($table)->condition('workspace_id', $source->id())->countQuery()->execute()->fetchField(), $table);
    }
    $this->assertSame(0, (int) $database->select('og_membership')->condition('entity_type', 'bb_workspace')->condition('entity_id', (string) $source->id())->countQuery()->execute()->fetchField());
  }

  /**
   * Moved tickets are queued for the search index.
   */
  public function testSearchTracksMovedTickets(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $this->populate($source, $target);
    $index = Index::load('bb_tickets');
    self::assertNotNull($index);
    $index->indexItems();
    $tracker = $index->getTrackerInstance();
    $this->assertSame(0, $tracker->getRemainingItemsCount());

    $this->transfer()->transfer($source, $target, $this->owner);

    $this->assertSame(1, $tracker->getRemainingItemsCount());
  }

}
