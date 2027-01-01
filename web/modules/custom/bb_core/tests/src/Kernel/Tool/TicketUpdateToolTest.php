<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Updating a ticket through its tool changes only the given fields.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TicketUpdateToolTest extends BakersToolTestBase {

  use ForeignWorkspaceTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_environment');
    $this->installEntitySchema('bb_machine');
    Role::load('skill_user')->grantPermissions(['view bb_environment'])->save();
  }

  /**
   * Title and description change in one call; nothing else does.
   */
  public function testUpdatesTitleAndDescription(): void {
    $ticket = $this->ticket('TU-1', ['assignee_user_id' => $this->actor->id()]);
    $out = $this->outputs($this->runTool('bakers_ticket_update', [
      'ticket' => $ticket->getIdentifier(),
      'title' => 'Clarified title',
      'description' => 'Clarified *ask*.',
    ]));
    self::assertSame([
      'links' => [],
      'reviewers' => [],
      'assignee' => ['uuid' => $this->actor->uuid(), 'name' => 'actor', 'mail' => NULL, 'service_account' => FALSE],
      'identifier' => $ticket->getIdentifier(),
      'title' => 'Clarified title',
      'description' => 'Clarified *ask*.',
      'conductor' => NULL,
      'labels' => [],
      'frozen' => FALSE,
      'priority' => NULL,
      'time_estimate' => NULL,
      'origin' => NULL,
      'environments' => [],
      'referenced_tickets' => [],
      'blocked_by' => [],
      'base_branch' => 'main',
      'parent' => NULL,
      'milestone' => NULL,
    ], $out);
    $stored = $this->reload($ticket);
    self::assertSame('Clarified title', $stored->label());
    self::assertSame('Clarified *ask*.', $stored->get('description')->value);
    self::assertSame((string) $this->actor->id(), (string) $stored->get('assignee_user_id')->target_id);
    self::assertSame($ticket->get('state')->value, $stored->get('state')->value);
    self::assertTrue($stored->get('conductor_id')->isEmpty());
  }

  /**
   * An updater who may not view the conductor gets none back.
   */
  public function testUnviewableConductorIsNotReturned(): void {
    $conductor = $this->conductor((int) $this->project->id());
    $ticket = $this->ticket('TU-hidden-conductor', ['conductor_id' => $conductor->id()]);
    $guest = $this->account('guest', ['skill_user']);
    $this->addMembership($this->workspace, $guest, ['guest']);
    $this->addMembership($this->project->get('teams')->entity, $guest);
    $this->container->get('current_user')->setAccount($guest);
    self::assertFalse($conductor->access('view', $guest));
    $out = $this->outputs($this->runTool('bakers_ticket_update', [
      'ticket' => $ticket->getIdentifier(),
      'title' => 'Renamed',
    ]));
    self::assertSame('Renamed', $out['title']);
    self::assertNull($out['conductor']);
    self::assertSame((string) $conductor->id(), (string) $this->reload($ticket)->get('conductor_id')->target_id);
  }

  /**
   * A referenced ticket the caller cannot read is not named, but stays.
   */
  public function testUnreadableReferencedTicketIsNotReturned(): void {
    $readable = $this->ticket('TU-readable');
    [$workspace] = $this->foreignWorkspace();
    $group = $this->entity('bb_group', ['name' => 'foreign-group', 'workspace_id' => $workspace->id()]);
    $project = $this->entity('bb_project', ['name' => 'foreign-project', 'group_id' => $group->id()]);
    $hidden = $this->ticket('FX-R', ['project_id' => $project->id()]);
    $ticket = $this->ticket('TU-refs', ['referenced_tickets' => [$hidden->id(), $readable->id()]]);
    // Rights from the workspace rank alone, as on a real site.
    $member = $this->account('member');
    $this->addMembership($this->workspace, $member, ['contributor']);
    $this->addMembership($this->project->get('teams')->entity, $member);
    $this->container->get('current_user')->setAccount($member);
    self::assertFalse($hidden->access('view', $member));
    $out = $this->outputs($this->runTool('bakers_ticket_update', [
      'ticket' => $ticket->getIdentifier(),
      'title' => 'Renamed',
    ]));
    self::assertSame([$readable->getIdentifier()], $out['referenced_tickets']);
    self::assertCount(2, $this->reload($ticket)->get('referenced_tickets'));
  }

  /**
   * An empty assignee clears it; a conductor's owner fills it again on save.
   */
  public function testEmptyAssigneeClears(): void {
    $ticket = $this->ticket('TU-clear', ['assignee_user_id' => $this->actor->id()]);
    $result = $this->runTool('bakers_ticket_update', ['ticket' => $ticket->uuid(), 'assignee' => '']);
    self::assertNull($this->outputs($result)['assignee']);
    self::assertSame('Ticket updated.', (string) $result->getMessage());
    self::assertTrue($this->reload($ticket)->get('assignee_user_id')->isEmpty());
    // BbTicket::preSave() derives an empty assignee from the conductor.
    $member = $this->account('member');
    $this->addMembership($this->workspace, $member, ['contributor']);
    $this->container->get('bb_core.workspace_read_scope')->reset();
    $conductor = $this->conductor((int) $this->project->id());
    $owned = $this->ticket('TU-clear-owned', ['assignee_user_id' => $member->id(), 'conductor_id' => $conductor->id()]);
    $result = $this->runTool('bakers_ticket_update', ['ticket' => $owned->uuid(), 'assignee' => '']);
    $out = $this->outputs($result);
    self::assertSame($this->actor->uuid(), $out['assignee']['uuid']);
    self::assertSame("Ticket updated; the assignee was refilled from the conductor's owner.", (string) $result->getMessage());
    self::assertSame((string) $conductor->id(), (string) $this->reload($owned)->get('conductor_id')->target_id);
  }

  /**
   * An empty title is refused with the field's validation message.
   */
  public function testEmptyTitleIsRefused(): void {
    $ticket = $this->ticket('TU-11');
    $result = $this->runTool('bakers_ticket_update', [
      'ticket' => $ticket->getIdentifier(),
      'title' => '',
      'description' => 'Not saved either.',
    ]);
    $this->assertFailure($result, 'Invalid input: title: ');
    $stored = $this->reload($ticket);
    self::assertSame('TU-11', $stored->label());
    self::assertNull($stored->get('description')->value);
  }

  /**
   * The tool offers no input for state, terms or approvals.
   */
  public function testInputsAreLimitedToEditableFields(): void {
    $definition = $this->container->get('plugin.manager.tool')->getDefinition('bakers_ticket_update');
    self::assertSame([
      'ticket', 'title', 'description', 'conductor', 'assignee', 'labels_add', 'labels_remove', 'frozen', 'priority',
      'time_estimate', 'origin', 'environments_add', 'environments_remove', 'referenced_tickets_add', 'referenced_tickets_remove', 'reviewers_add',
      'reviewers_remove', 'links_add', 'links_remove',
      'blocked_by_add', 'blocked_by_remove', 'base_branch', 'parent', 'milestone',
    ], array_keys($definition->getInputDefinitions()));
  }

  /**
   * An active conductor in the given project, owned by the actor.
   */
  private function conductor(int $project_id): ContentEntityInterface {
    $conductor = $this->container->get('entity_type.manager')->getStorage('bb_conductor')->create([
      'conductor_id' => $this->randomMachineName(),
      'label' => "conductor-$project_id",
      'owner_user_id' => $this->actor->id(),
      'active' => TRUE,
      'status' => 'online',
      'project_id' => $project_id,
    ]);
    assert($conductor instanceof ContentEntityInterface);
    $conductor->save();
    return $conductor;
  }

}
