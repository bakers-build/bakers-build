<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\Core\Entity\ContentEntityInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Milestones through the tools: project editors write, readers list and set.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class MilestoneToolTest extends BakersToolTestBase {

  use ForeignWorkspaceTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_milestone');
  }

  /**
   * A lead creates, changes and deletes; the list follows, dated first.
   */
  public function testLeadManagesMilestones(): void {
    $this->actAsLead();
    $created = $this->outputs($this->runTool('bakers_milestone_create', [
      'project' => 'TOOLPROJEC',
      'name' => 'Launch',
      'date' => '2027-03-01',
    ]));
    self::assertSame(['name' => 'Launch', 'date' => '2027-03-01', 'project' => 'TOOLPROJEC'], array_diff_key($created, [
      'uuid' => 0,
    ]));
    $this->milestone('Someday');
    $this->milestone('Beta', '2027-01-01');

    $updated = $this->outputs($this->runTool('bakers_milestone_update', [
      'project' => 'TOOLPROJEC',
      'milestone' => 'Launch',
      'name' => 'Go-live',
    ]));
    self::assertSame([
      'uuid' => $created['uuid'],
      'name' => 'Go-live',
      'date' => '2027-03-01',
      'project' => 'TOOLPROJEC',
    ], $updated);
    $cleared = $this->outputs($this->runTool('bakers_milestone_update', [
      'project' => 'TOOLPROJEC',
      'milestone' => $created['uuid'],
      'date' => '',
    ]));
    self::assertNull($cleared['date']);
    $this->runTool('bakers_milestone_update', [
      'project' => 'TOOLPROJEC',
      'milestone' => 'Go-live',
      'date' => '2027-02-01',
    ]);

    self::assertSame(['Beta', 'Go-live', 'Someday'], $this->listed());
    $deleted = $this->outputs($this->runTool('bakers_milestone_delete', [
      'project' => 'TOOLPROJEC',
      'milestone' => 'Go-live',
    ]));
    self::assertSame(['uuid' => $created['uuid'], 'name' => 'Go-live'], $deleted);
    self::assertSame(['Beta', 'Someday'], $this->listed());
  }

  /**
   * A taken name, a wrong date and an unknown milestone save nothing.
   */
  public function testInvalidInputIsRefused(): void {
    $this->milestone('Launch');
    $this->milestone('Beta');
    $this->actAsLead();
    $project = ['project' => 'TOOLPROJEC'];
    $this->assertFailure($this->runTool('bakers_milestone_create', $project + ['name' => 'Launch']), 'A milestone named Launch already exists');
    $this->assertFailure($this->runTool('bakers_milestone_create', $project + ['name' => 'New', 'date' => 'soon']), 'Enter a date as YYYY-MM-DD.');
    $this->assertFailure($this->runTool('bakers_milestone_update', $project + [
      'milestone' => 'Beta',
      'name' => 'Launch',
    ]), 'A milestone named Launch already exists');
    $this->assertFailure($this->runTool('bakers_milestone_update', $project + ['milestone' => 'Nowhere', 'name' => 'X']), 'Milestone Nowhere is not one of project TOOLPROJEC’s milestones.');
    self::assertSame(['Beta', 'Launch'], $this->listed());
  }

  /**
   * A contributor lists but writes nothing; a stranger sees no project.
   */
  public function testOnlyProjectEditorsWrite(): void {
    $this->milestone('Launch');
    $project = ['project' => 'TOOLPROJEC'];
    $writes = [
      'bakers_milestone_create' => ['name' => 'New'],
      'bakers_milestone_update' => ['milestone' => 'Launch', 'name' => 'New'],
      'bakers_milestone_delete' => ['milestone' => 'Launch'],
    ];
    foreach ($writes as $tool => $input) {
      $this->assertFailure($this->runTool($tool, $project + $input), 'milestones of project TOOLPROJEC');
    }
    self::assertSame(['Launch'], $this->listed());
    $this->foreignWorkspace();
    foreach ($writes + ['bakers_milestone_list' => []] as $tool => $input) {
      $this->assertFailure($this->runTool($tool, $project + $input), 'Project TOOLPROJEC does not exist or is not readable.');
    }
  }

  /**
   * Whoever may edit the ticket sets its milestone; empty clears it.
   */
  public function testTicketUpdateSetsAndClears(): void {
    $launch = $this->milestone('Launch', '2027-03-01');
    $ticket = $this->ticket('MS-1');
    $child = $this->ticket('MS-2', ['parent_id' => $ticket->id()]);
    $row = ['uuid' => $launch->uuid(), 'name' => 'Launch', 'date' => '2027-03-01'];

    $out = $this->outputs($this->runTool('bakers_ticket_update', [
      'ticket' => $ticket->getIdentifier(),
      'milestone' => 'Launch',
    ]));
    self::assertSame($row + ['inherited' => FALSE], $out['milestone']);
    $read = $this->outputs($this->runTool('bakers_ticket_read', ['ticket' => $child->getIdentifier()]));
    self::assertSame($row + ['inherited' => TRUE], $read['milestone']);

    $this->outputs($this->runTool('bakers_ticket_update', ['ticket' => $ticket->getIdentifier(), 'milestone' => '']));
    self::assertTrue($this->reload($ticket)->get('milestone_id')->isEmpty());
    $out = $this->outputs($this->runTool('bakers_ticket_update', [
      'ticket' => $ticket->getIdentifier(),
      'milestone' => $launch->uuid(),
    ]));
    self::assertSame('Launch', $out['milestone']['name']);
  }

  /**
   * A foreign milestone, a closed ticket and a reader are refused.
   */
  public function testTicketUpdateRefusals(): void {
    $this->milestone('Launch');
    $other = $this->entity('bb_project', ['name' => 'other', 'group_id' => $this->project->get('group_id')->target_id]);
    $foreign = $this->entity('bb_milestone', ['name' => 'Elsewhere', 'project_id' => $other->id()]);
    $ticket = $this->ticket('MS-3');
    foreach (['Elsewhere', (string) $foreign->uuid(), 'Nowhere'] as $value) {
      $this->assertFailure($this->runTool('bakers_ticket_update', [
        'ticket' => $ticket->getIdentifier(),
        'milestone' => $value,
      ]), "Milestone $value is not one of the project’s milestones.");
    }
    $closed = $this->ticket('MS-4', ['state' => 'done']);
    $this->assertFailure($this->runTool('bakers_ticket_update', [
      'ticket' => $closed->getIdentifier(),
      'milestone' => 'Launch',
    ]), 'is closed and can no longer be changed.');
    $guest = $this->account('guest', ['skill_user']);
    $guest->set('roles', [])->save();
    $this->addMembership($this->workspace, $guest, ['guest']);
    $this->addMembership($this->project->get('teams')->entity, $guest);
    $this->container->get('current_user')->setAccount($guest);
    self::assertFalse($this->runTool('bakers_ticket_update', [
      'ticket' => $ticket->getIdentifier(),
      'milestone' => 'Launch',
    ])->isSuccess());
    self::assertTrue($this->reload($ticket)->get('milestone_id')->isEmpty());
  }

  /**
   * Acts as a new lead of the project's workspace.
   */
  private function actAsLead(): void {
    $lead = $this->account('lead', ['skill_user']);
    $this->addMembership($this->workspace, $lead, ['lead']);
    $this->container->get('current_user')->setAccount($lead);
  }

  /**
   * A stored milestone of the actor's project.
   */
  private function milestone(string $name, ?string $date = NULL): ContentEntityInterface {
    return $this->entity('bb_milestone', ['name' => $name, 'date' => $date, 'project_id' => $this->project->id()]);
  }

  /**
   * The names the list tool returns, in order.
   *
   * @return array<string>
   *   Milestone names.
   */
  private function listed(): array {
    return array_column($this->outputs($this->runTool('bakers_milestone_list', ['project' => 'TOOLPROJEC']))['milestones'], 'name');
  }

}
