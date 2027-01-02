<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\bb_core\Entity\BbVocabulary;
use Drupal\Core\Database\Database;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies what deleting an entity blocks, cascades and detaches.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class EntityDeleteRulesTest extends KernelTestBase {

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
      'user', 'og_membership', 'bb_workspace', 'bb_group', 'bb_project',
      'bb_team', 'bb_environment', 'bb_conductor', 'bb_machine', 'bb_ticket',
      'bb_ticket_template', 'bb_comment', 'bb_thread', 'bb_run', 'bb_term', 'bb_invite',
      'bb_profile',
    ] as $type) {
      $this->installEntitySchema($type);
    }
  }

  /**
   * Creates and saves an entity.
   *
   * @param string $type
   *   The entity type ID.
   * @param array<string, mixed> $values
   *   The field values.
   */
  private function make(string $type, array $values = []): ContentEntityInterface {
    $entity = $this->container->get('entity_type.manager')->getStorage($type)->create($values);
    assert($entity instanceof ContentEntityInterface);
    $entity->save();
    return $entity;
  }

  /**
   * Reloads an entity from storage, or NULL once it is gone.
   */
  private function reload(ContentEntityInterface $entity): ?ContentEntityInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage($entity->getEntityTypeId());
    $storage->resetCache([$entity->id()]);
    $loaded = $storage->load($entity->id());
    assert($loaded === NULL || $loaded instanceof ContentEntityInterface);
    return $loaded;
  }

  /**
   * Creates a ticket.
   *
   * @param array<string, mixed> $values
   *   Extra field values.
   */
  private function ticket(array $values = []): ContentEntityInterface {
    return $this->make('bb_ticket', $values + ['title' => 'T', 'workflow' => 'bb_work']);
  }

  /**
   * Deleting one side of a replacement keeps the other, without the mark.
   */
  public function testCommentDetachesFromItsSuccessor(): void {
    $ticket = $this->ticket();
    $make = fn (array $values = []): ContentEntityInterface => $this->make('bb_comment', $values + [
      'ticket_id' => $ticket->id(),
      'body' => ['value' => 'x', 'format' => 'bb_rich'],
    ]);
    $old = $make();
    $new = $make(['replaces' => $old->id()]);
    $newest = $make(['replaces' => $new->id()]);

    $old->delete();
    $this->assertTrue($this->reload($new)?->get('replaces')->isEmpty());

    $newest->delete();
    $this->assertNotNull($this->reload($new));

    // The ticket still takes a chain of comments with it.
    $make(['replaces' => $new->id()]);
    $ticket->delete();
    $this->assertSame([], $this->container->get('entity_type.manager')->getStorage('bb_comment')->loadMultiple());
  }

  /**
   * A ticket takes its comments and runs with it and detaches the rest.
   */
  public function testTicketCascadesCommentsAndRunsAndDetachesTickets(): void {
    $ticket = $this->ticket();
    $comment = $this->make('bb_comment', [
      'ticket_id' => $ticket->id(),
      'body' => ['value' => 'x', 'format' => 'bb_rich'],
    ]);
    $run = $this->make('bb_run', ['ticket_id' => $ticket->id()]);
    $child = $this->ticket([
      'parent_id' => $ticket->id(),
      'blocked_by' => [$ticket->id()],
      'referenced_tickets' => [$ticket->id()],
    ]);

    $ticket->delete();

    $this->assertNull($this->reload($comment));
    $this->assertNull($this->reload($run));
    $child = $this->reload($child);
    $this->assertNotNull($child);
    $this->assertTrue($child->get('parent_id')->isEmpty());
    $this->assertTrue($child->get('blocked_by')->isEmpty());
    $this->assertTrue($child->get('referenced_tickets')->isEmpty());
  }

  /**
   * Asserts that deleting the entity throws and leaves it in place.
   */
  private function assertBlocked(ContentEntityInterface $entity): void {
    $rules = $this->container->get('bb_core.entity_delete_rules');
    $this->assertNotEmpty($rules->references($entity)['block']);
    try {
      $entity->delete();
      $this->fail('The delete was not blocked.');
    }
    catch (EntityStorageException) {
    }
    $this->assertNotNull($this->reload($entity));
  }

  /**
   * A project with tickets is blocked; an empty one takes its parts with it.
   */
  public function testProjectBlocksOnTicketsAndCascadesItsParts(): void {
    $group = $this->make('bb_group', ['name' => 'G']);
    $project = $this->make('bb_project', ['name' => 'P', 'group_id' => $group->id()]);
    $ticket = $this->ticket(['project_id' => $project->id()]);
    $this->assertBlocked($project);

    $ticket->delete();
    $environment = $this->make('bb_environment', ['name' => 'E', 'project_id' => $project->id()]);
    $template = $this->make('bb_ticket_template', ['name' => 'Tpl', 'project_id' => $project->id()]);
    $project->delete();
    $this->assertNull($this->reload($project));
    $this->assertNull($this->reload($environment));
    $this->assertNull($this->reload($template));
  }

  /**
   * A project's conductor is deleted with it.
   */
  public function testProjectDeletesItsConductor(): void {
    $group = $this->make('bb_group', ['name' => 'G']);
    $project = $this->make('bb_project', ['name' => 'P', 'group_id' => $group->id()]);
    $conductor = $this->make('bb_conductor', ['label' => 'C', 'project_id' => $project->id()]);

    $references = $this->container->get('bb_core.entity_delete_rules')->references($project);
    $this->assertSame([], $references['block']);
    $this->assertSame([$conductor->id()], array_map(fn ($entity) => $entity->id(), $references['cascade']));

    $project->delete();

    $this->assertNull($this->reload($project));
    $this->assertNull($this->reload($conductor));
  }

  /**
   * Looking for blockers under a cascade does not load what it only detaches.
   */
  public function testCascadeBlockersSkipDetachedReferences(): void {
    $group = $this->make('bb_group', ['name' => 'G']);
    $project = $this->make('bb_project', ['name' => 'P', 'group_id' => $group->id()]);
    $this->make('bb_conductor', ['label' => 'C', 'project_id' => $project->id()]);

    Database::startLog('delete_rules');
    $this->container->get('bb_core.entity_delete_rules')->references($project);
    $queries = array_column(Database::getLog('delete_rules'), 'query');

    $this->assertSame([], array_values(array_filter($queries, fn(string $query) => str_contains($query, 'bb_run'))));
  }

  /**
   * A group a project uses is blocked.
   */
  public function testGroupBlocksWhileProjectUsesIt(): void {
    $group = $this->make('bb_group', ['name' => 'G']);
    $project = $this->make('bb_project', ['name' => 'P', 'group_id' => $group->id()]);
    $this->assertBlocked($group);
    $project->delete();
    $group->delete();
    $this->assertNull($this->reload($group));
  }

  /**
   * A project's only team is blocked; a shared team and invites are detached.
   */
  public function testTeamBlocksAsOnlyTeamAndDetachesOtherwise(): void {
    $team = $this->make('bb_team', ['name' => 'A']);
    $other = $this->make('bb_team', ['name' => 'B']);
    $sole = $this->make('bb_project', ['name' => 'Sole', 'teams' => [$team->id()]]);
    $this->assertBlocked($team);

    $sole->delete();
    $shared = $this->make('bb_project', ['name' => 'Shared', 'teams' => [$team->id(), $other->id()]]);
    $invite = $this->make('bb_invite', ['team_id' => $team->id(), 'email' => 'a@example.com']);
    $team->delete();
    $shared = $this->reload($shared);
    $this->assertNotNull($shared);
    $this->assertSame([['target_id' => $other->id()]], array_map(fn($v) => ['target_id' => (string) $v['target_id']], $shared->get('teams')->getValue()));
    $invite = $this->reload($invite);
    $this->assertNotNull($invite);
    $this->assertTrue($invite->get('team_id')->isEmpty());
  }

  /**
   * A term in use as type or recipe is blocked; as a label it is detached.
   */
  public function testTermBlocksAsTypeOrRecipeAndDetachesAsLabel(): void {
    foreach (['type', 'recipe', 'label'] as $vid) {
      BbVocabulary::create(['id' => $vid, 'label' => $vid])->save();
    }
    $type = $this->make('bb_term', ['vid' => 'type', 'name' => 'feature']);
    $recipe = $this->make('bb_term', ['vid' => 'recipe', 'name' => 'matt']);
    $label = $this->make('bb_term', ['vid' => 'label', 'name' => 'ui']);
    $typed = $this->ticket(['ticket_type' => $type->id()]);
    $template = $this->make('bb_ticket_template', ['name' => 'Tpl', 'recipe' => $recipe->id()]);
    $labelled = $this->ticket(['labels' => [$label->id()]]);
    $this->assertBlocked($type);
    $this->assertBlocked($recipe);

    $typed->delete();
    $template->delete();
    $type->delete();
    $recipe->delete();
    $label->delete();
    $this->assertNull($this->reload($type));
    $this->assertNull($this->reload($recipe));
    $labelled = $this->reload($labelled);
    $this->assertNotNull($labelled);
    $this->assertTrue($labelled->get('labels')->isEmpty());
  }

  /**
   * An environment is detached from the tickets that name it.
   */
  public function testEnvironmentDetachesFromTickets(): void {
    $environment = $this->make('bb_environment', ['name' => 'E']);
    $ticket = $this->ticket(['environments' => [$environment->id()]]);
    $environment->delete();
    $ticket = $this->reload($ticket);
    $this->assertNotNull($ticket);
    $this->assertTrue($ticket->get('environments')->isEmpty());
  }

  /**
   * A machine takes its conductors; a conductor is detached from its work.
   */
  public function testMachineCascadesConductorsWhichDetach(): void {
    $machine = $this->make('bb_machine', ['name' => 'M']);
    $conductor = $this->make('bb_conductor', ['label' => 'C', 'machine' => $machine->id()]);
    $ticket = $this->ticket(['conductor_id' => $conductor->id()]);
    // Finished: a detached ticket would cancel an active run first.
    $run = $this->make('bb_run', [
      'ticket_id' => $ticket->id(),
      'conductor_id' => $conductor->id(),
      'state' => 'completed',
    ]);
    $template = $this->make('bb_ticket_template', ['name' => 'Tpl', 'conductor_id' => $conductor->id()]);

    $machine->delete();
    $this->assertNull($this->reload($conductor));
    foreach ([$ticket, $run, $template] as $referencing) {
      $referencing = $this->reload($referencing);
      $this->assertNotNull($referencing);
      $this->assertTrue($referencing->get('conductor_id')->isEmpty());
    }
  }

  /**
   * A workspace with a group or team is blocked; its own config goes with it.
   */
  public function testWorkspaceBlocksOnStructureAndCascadesItsConfig(): void {
    $workspace = $this->make('bb_workspace', ['name' => 'W', 'slug' => 'w']);
    $group = $this->make('bb_group', ['name' => 'G', 'workspace_id' => $workspace->id()]);
    $team = $this->make('bb_team', ['name' => 'T', 'workspace_id' => $workspace->id()]);
    $this->assertBlocked($workspace);

    $group->delete();
    $team->delete();
    BbVocabulary::create(['id' => 'type', 'label' => 'type'])->save();
    $term = $this->make('bb_term', ['vid' => 'type', 'name' => 'feature', 'workspace_id' => $workspace->id()]);
    $invite = $this->make('bb_invite', ['email' => 'a@example.com', 'workspace_id' => $workspace->id()]);
    // The template's own term goes with the workspace, not blocking it.
    $template = $this->make('bb_ticket_template', [
      'name' => 'Tpl',
      'workspace_id' => $workspace->id(),
      'ticket_type' => $term->id(),
    ]);
    $workspace->delete();
    $this->assertNull($this->reload($workspace));
    $this->assertNull($this->reload($term));
    $this->assertNull($this->reload($invite));
    $this->assertNull($this->reload($template));
  }

  /**
   * The workspace's first team goes with it; any later team blocks.
   */
  public function testWorkspaceDeletesItsFirstTeamOnly(): void {
    $rules = $this->container->get('bb_core.entity_delete_rules');
    $workspace = $this->make('bb_workspace', ['name' => 'W', 'slug' => 'w']);
    $first = $this->make('bb_team', ['name' => 'First', 'workspace_id' => $workspace->id()]);
    $ids = fn(array $entities) => array_map(fn($e) => $e->getEntityTypeId() . ':' . $e->id(), $entities);

    $references = $rules->references($workspace);
    $this->assertSame([], $references['block']);
    $this->assertContains('bb_team:' . $first->id(), $ids($references['cascade']));

    $second = $this->make('bb_team', ['name' => 'Second', 'workspace_id' => $workspace->id()]);
    $references = $rules->references($workspace);
    $this->assertSame(['bb_team:' . $second->id()], $ids($references['block']));
    $this->assertBlocked($workspace);
    $this->assertNotNull($this->reload($first));

    $second->delete();
    $this->reload($workspace)?->delete();
    $this->assertNull($this->reload($workspace));
    $this->assertNull($this->reload($first));
  }

  /**
   * A workspace takes its members' profiles with it.
   */
  public function testWorkspaceDeletesItsProfiles(): void {
    $workspace = $this->make('bb_workspace', ['name' => 'W', 'slug' => 'w']);
    $other = $this->make('bb_workspace', ['name' => 'O', 'slug' => 'o']);
    $user = $this->make('user', ['name' => 'u']);
    $profile = $this->make('bb_profile', ['uid' => $user->id(), 'workspace_id' => $workspace->id()]);
    $kept = $this->make('bb_profile', ['uid' => $user->id(), 'workspace_id' => $other->id()]);

    $workspace->delete();

    $this->assertNull($this->reload($profile));
    $this->assertNotNull($this->reload($kept));
  }

  /**
   * A deleted project leaves the profiles that marked it as favorite.
   */
  public function testProjectDeleteDetachesFavorites(): void {
    $workspace = $this->make('bb_workspace', ['name' => 'W', 'slug' => 'w']);
    $group = $this->make('bb_group', ['name' => 'G', 'workspace_id' => $workspace->id()]);
    $project = $this->make('bb_project', ['name' => 'P', 'group_id' => $group->id()]);
    $kept = $this->make('bb_project', ['name' => 'Q', 'group_id' => $group->id()]);
    $user = $this->make('user', ['name' => 'u']);
    $profile = $this->make('bb_profile', [
      'uid' => $user->id(),
      'workspace_id' => $workspace->id(),
      'favorite_projects' => [$project->id(), $kept->id()],
    ]);

    $project->delete();

    $reloaded = $this->reload($profile);
    $this->assertNotNull($reloaded);
    $this->assertSame([(int) $kept->id()], array_map('intval', array_column($reloaded->get('favorite_projects')->getValue(), 'target_id')));
  }

}
