<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Ticket;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Tests\bb_core\Kernel\Tool\BakersToolTestBase;
use Drupal\Tests\bb_core\Kernel\Tool\ForeignWorkspaceTrait;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Ticket\TicketInputException;
use Drupal\bb_core\Ticket\TicketWriter;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A new ticket carries Markdown, terms and its parent, or is not created.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TicketWriterCreateTest extends BakersToolTestBase {

  use ForeignWorkspaceTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    Role::load('skill_user')->grantPermissions(['create bb_ticket'])->save();
  }

  /**
   * The service under test.
   */
  private function writer(): TicketWriter {
    return $this->container->get('bb_core.ticket_writer');
  }

  /**
   * Creates as the current user and reads the result as that user.
   *
   * @param array<string, mixed> $values
   *   The new ticket's values.
   *
   * @return array<string, mixed>
   *   The projection of the saved ticket.
   */
  private function create(array $values): array {
    $account = $this->container->get('current_user')->getAccount();
    return $this->container->get('bb_core.ticket_payload')->project($this->writer()->create($values, $account), $account);
  }

  /**
   * Asserts that the current user's write is refused with this text.
   *
   * @param array<string, mixed> $values
   *   The new ticket's values.
   * @param string $message
   *   Part of the refusal.
   */
  private function assertRefused(array $values, string $message): void {
    try {
      $this->create($values);
    }
    catch (TicketInputException $e) {
      self::assertStringContainsString($message, $e->getMessage());
      return;
    }
    self::fail("The write is refused: $message");
  }

  /**
   * Stores title, Markdown description, terms by name and the parent.
   */
  public function testCreateStoresFieldsAndTerms(): void {
    $type = $this->term('type', 'feature');
    $recipe = $this->term('recipe', 'matt');
    $parent = $this->ticket('TC-1');
    $description = "## Why\n\n- `one` \$step\n";
    $out = $this->create([
      'title' => 'New work',
      'workflow' => 'bb_work',
      'description' => $description,
      'project' => $this->project->uuid(),
      'type' => 'feature',
      'recipe' => 'matt',
      'parent' => $parent->getIdentifier(),
    ]);
    $stored = $this->container->get('entity.repository')->loadEntityByUuid('bb_ticket', $out['id']);
    self::assertInstanceOf(BbTicketInterface::class, $stored);
    self::assertSame('New work', $stored->get('title')->value);
    self::assertSame($description, $stored->get('description')->value);
    self::assertSame('bb_rich', $stored->get('description')->format);
    self::assertSame('qualification', $stored->get('state')->value);
    self::assertSame('qualification', $out['state']);
    self::assertSame($this->project->id(), $stored->get('project_id')->target_id);
    self::assertSame($type->id(), $stored->get('ticket_type')->target_id);
    self::assertSame($recipe->id(), $stored->get('recipe')->target_id);
    self::assertSame($parent->id(), $stored->get('parent_id')->target_id);
  }

  /**
   * Blockers named by identifier or UUID are stored on the new ticket.
   */
  public function testCreatesBlockedTicket(): void {
    $first = $this->ticket('TC-B1');
    $second = $this->ticket('TC-B2');
    $out = $this->create([
      'title' => 'Waits',
      'workflow' => 'bb_work',
      'project' => $this->project->uuid(),
      'blocked_by' => [$first->getIdentifier(), $second->uuid()],
    ]);
    $stored = $this->container->get('entity.repository')->loadEntityByUuid('bb_ticket', $out['id']);
    self::assertInstanceOf(BbTicketInterface::class, $stored);
    self::assertSame([$first->id(), $second->id()], array_map('strval', array_column($stored->get('blocked_by')->getValue(), 'target_id')));
  }

  /**
   * A blocker of another project, closed or unreadable creates nothing.
   */
  public function testRefusedBlockerCreatesNothing(): void {
    $etm = $this->container->get('entity_type.manager');
    $other = $etm->getStorage('bb_project')->create([
      'name' => 'other-project',
      'group_id' => $this->project->get('group_id')->target_id,
      'teams' => [$this->project->get('teams')->target_id],
    ]);
    $other->save();
    $elsewhere = $this->ticket('TC-OTHER', ['project_id' => $other->id()])->getIdentifier();
    $done = $this->ticket('TC-DONE', ['state' => 'done'])->getIdentifier();
    $foreign = $etm->getStorage('bb_workspace')->create([
      'name' => 'foreign',
      'slug' => 'foreign',
      'owner_user_id' => $this->account('stranger')->id(),
    ]);
    $foreign->save();
    $group = $etm->getStorage('bb_group')->create(['name' => 'foreign-group', 'workspace_id' => $foreign->id()]);
    $group->save();
    $hidden = $etm->getStorage('bb_project')->create(['name' => 'foreign-project', 'group_id' => $group->id()]);
    $hidden->save();
    $unreadable = $this->ticket('TC-HIDDEN', ['project_id' => $hidden->id()])->getIdentifier();
    $storage = $etm->getStorage('bb_ticket');
    $before = $storage->getQuery()->accessCheck(FALSE)->count()->execute();
    foreach ([
      $elsewhere => 'Choose open blocking tickets from this ticket',
      $done => 'Choose open blocking tickets from this ticket',
      $unreadable => "Ticket $unreadable does not exist or is not readable.",
      'NOPE-3' => 'Ticket NOPE-3 does not exist or is not readable.',
    ] as $blocker => $message) {
      $this->assertRefused([
        'title' => 'Never',
        'workflow' => 'bb_work',
        'project' => $this->project->uuid(),
        'blocked_by' => [$blocker],
      ], $message);
    }
    self::assertSame($before, $storage->getQuery()->accessCheck(FALSE)->count()->execute());
  }

  /**
   * A given priority is stored; without one the ticket has none.
   */
  public function testCreatesWithPriority(): void {
    $values = ['title' => 'Urgent', 'workflow' => 'bb_work', 'project' => $this->project->uuid()];
    $repository = $this->container->get('entity.repository');
    $high = $repository->loadEntityByUuid('bb_ticket', $this->create($values + ['priority' => 1])['id']);
    self::assertInstanceOf(BbTicketInterface::class, $high);
    self::assertSame('1', (string) $high->get('priority')->value);
    $none = $repository->loadEntityByUuid('bb_ticket', $this->create($values)['id']);
    self::assertInstanceOf(BbTicketInterface::class, $none);
    self::assertTrue($none->get('priority')->isEmpty());
  }

  /**
   * A given time estimate is stored in seconds; 0 or none leaves it unset.
   */
  public function testCreatesWithTimeEstimate(): void {
    $values = ['title' => 'Estimated', 'workflow' => 'bb_work', 'project' => $this->project->uuid()];
    $repository = $this->container->get('entity.repository');
    $hour = $repository->loadEntityByUuid('bb_ticket', $this->create($values + ['time_estimate' => 3600])['id']);
    self::assertInstanceOf(BbTicketInterface::class, $hour);
    self::assertSame('3600', (string) $hour->get('time_estimate')->value);
    $zero = $repository->loadEntityByUuid('bb_ticket', $this->create($values + ['time_estimate' => 0])['id']);
    self::assertInstanceOf(BbTicketInterface::class, $zero);
    self::assertTrue($zero->get('time_estimate')->isEmpty());
  }

  /**
   * A given origin is stored trimmed and returned; a blank one stores none.
   */
  public function testCreatesWithOrigin(): void {
    $values = ['title' => 'From Jira', 'workflow' => 'bb_work', 'project' => $this->project->uuid()];
    $repository = $this->container->get('entity.repository');
    $out = $this->create($values + ['origin' => ' https://jira.example.com/browse/LE-7 ']);
    self::assertSame('https://jira.example.com/browse/LE-7', $out['origin']);
    $stored = $repository->loadEntityByUuid('bb_ticket', $out['id']);
    self::assertInstanceOf(BbTicketInterface::class, $stored);
    self::assertSame('https://jira.example.com/browse/LE-7', $stored->get('origin')->value);
    $blank = $repository->loadEntityByUuid('bb_ticket', $this->create($values + ['origin' => '  '])['id']);
    self::assertInstanceOf(BbTicketInterface::class, $blank);
    self::assertTrue($blank->get('origin')->isEmpty());
  }

  /**
   * An origin that is no absolute http(s) URL creates nothing.
   */
  public function testInvalidOriginCreatesNothing(): void {
    $before = $this->ticketCount();
    $this->assertRefused([
      'title' => 'Never',
      'workflow' => 'bb_work',
      'project' => $this->project->uuid(),
      'origin' => 'ftp://x.example/1',
    ], 'Origin must be a full http or https URL of at most 2048 characters.');
    self::assertSame($before, $this->ticketCount());
  }

  /**
   * A negative time estimate creates nothing.
   */
  public function testNegativeTimeEstimateIsRefused(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_ticket');
    $before = $storage->getQuery()->accessCheck(FALSE)->count()->execute();
    $this->assertRefused([
      'title' => 'Never',
      'workflow' => 'bb_work',
      'project' => $this->project->uuid(),
      'time_estimate' => -1,
    ], 'Time estimate must be whole seconds from 0 to 2147483647.');
    self::assertSame($before, $storage->getQuery()->accessCheck(FALSE)->count()->execute());
  }

  /**
   * Any priority but 1, 2 or 3 is refused with the values; nothing is saved.
   */
  public function testInvalidPriorityIsRefused(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_ticket');
    $before = $storage->getQuery()->accessCheck(FALSE)->count()->execute();
    foreach ([4, 0] as $priority) {
      $this->assertRefused([
        'title' => 'Never',
        'workflow' => 'bb_work',
        'project' => $this->project->uuid(),
        'recipe' => 'priority-refused',
        'priority' => $priority,
      ], 'Priority must be 1 (High), 2 (Medium) or 3 (Low).');
    }
    self::assertSame($before, $storage->getQuery()->accessCheck(FALSE)->count()->execute());
    self::assertSame([], $this->container->get('entity_type.manager')->getStorage('bb_term')->loadByProperties(['name' => 'priority-refused']));
  }

  /**
   * A description at the limit is stored; an oversized create saves nothing.
   */
  public function testDescriptionByteBudget(): void {
    $body = str_repeat('é', 3072);
    $values = [
      'title' => 'Budget boundary',
      'workflow' => 'bb_work',
      'project' => $this->project->uuid(),
      'description' => $body,
    ];
    $out = $this->create($values);
    $stored = $this->container->get('entity.repository')->loadEntityByUuid('bb_ticket', $out['id']);
    self::assertInstanceOf(BbTicketInterface::class, $stored);
    self::assertSame($body, $stored->get('description')->value);
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_ticket');
    $before = $storage->getQuery()->accessCheck(FALSE)->count()->execute();
    $values['description'] .= 'x';
    $values['recipe'] = 'oversized-create';
    $this->assertRefused($values, 'description is 6145 UTF-8 bytes; limit 6144');
    self::assertSame($before, $storage->getQuery()->accessCheck(FALSE)->count()->execute());
    self::assertSame([], $this->container->get('entity_type.manager')->getStorage('bb_term')->loadByProperties(['name' => 'oversized-create']));
  }

  /**
   * A carrier ticket keeps the given branch; others get the derived one.
   */
  public function testCarrierBranchIsKeptAndOtherwiseDerived(): void {
    $carrier = $this->create([
      'title' => 'Release 1.2',
      'workflow' => 'bb_work',
      'project' => $this->project->uuid(),
      'branch_name' => 'release/1.2',
    ]);
    self::assertSame('release/1.2', $carrier['branch_name']);
    $derived = $this->create([
      'title' => 'Plain',
      'workflow' => 'bb_work',
      'project' => $this->project->uuid(),
    ]);
    self::assertStringStartsWith('feat/', $derived['branch_name']);
  }

  /**
   * A base branch is stored whatever the type; an invalid one creates none.
   */
  public function testBaseBranchIsStoredAndReadBack(): void {
    foreach (['feature', 'ship'] as $type) {
      $created = $this->create([
        'title' => 'Follow-up',
        'workflow' => 'bb_work',
        'project' => $this->project->uuid(),
        'type' => $type,
        'base_branch' => 'develop',
      ]);
      self::assertSame('develop', $created['base_branch'], $type);
      $stored = $this->container->get('entity.repository')->loadEntityByUuid('bb_ticket', $created['id']);
      self::assertInstanceOf(BbTicketInterface::class, $stored);
      self::assertSame('develop', $this->reload($stored)->get('base_branch')->value, $type);
    }
    $before = $this->ticketCount();
    $this->assertRefused([
      'title' => 'Never',
      'workflow' => 'bb_work',
      'project' => $this->project->uuid(),
      'base_branch' => 'bad..branch',
    ], 'base_branch_override');
    self::assertSame($before, $this->ticketCount());
  }

  /**
   * A sub-ticket takes no base branch of its own, whatever its type.
   */
  public function testBaseBranchWithParentCreatesNothing(): void {
    $parent = $this->create([
      'title' => 'Epic',
      'workflow' => 'bb_work',
      'project' => $this->project->uuid(),
    ]);
    $before = $this->ticketCount();
    foreach (['feature', 'ship'] as $type) {
      $this->assertRefused([
        'title' => 'Child',
        'workflow' => 'bb_work',
        'project' => $this->project->uuid(),
        'type' => $type,
        'parent' => $parent['identifier'],
        'base_branch' => 'next',
      ], $parent['branch_name'] . ', and cannot have its own. Leave base_branch empty.');
    }
    self::assertSame($before, $this->ticketCount());
  }

  /**
   * The project also resolves by its key.
   */
  public function testProjectByKey(): void {
    $this->project->set('key', 'TOOL')->save();
    $out = $this->create([
      'title' => 'By key',
      'workflow' => 'bb_work',
      'project' => 'TOOL',
    ]);
    self::assertSame('TOOL-1', $out['identifier']);
  }

  /**
   * A missing recipe term is created in the project's workspace.
   */
  public function testMissingRecipeIsCreated(): void {
    $out = $this->create([
      'title' => 'New recipe',
      'workflow' => 'bb_work',
      'project' => $this->project->uuid(),
      'recipe' => 'fresh',
    ]);
    $stored = $this->container->get('entity.repository')->loadEntityByUuid('bb_ticket', $out['id']);
    self::assertInstanceOf(BbTicketInterface::class, $stored);
    $recipe = $stored->get('recipe')->entity;
    self::assertInstanceOf(ContentEntityInterface::class, $recipe);
    self::assertSame('fresh', $recipe->label());
    self::assertSame($this->workspace->id(), $recipe->get('workspace_id')->target_id);
  }

  /**
   * The retired names are refused, naming ship; ship and ship are saved.
   */
  public function testRetiredDeploymentNamesPointToShip(): void {
    $values = ['title' => 'Release', 'workflow' => 'bb_work', 'project' => $this->project->uuid()];
    $this->assertRefused($values + ['type' => 'deployment'], 'The type deployment is now ship.');
    $this->assertRefused($values + ['recipe' => 'deploy-and-release'], 'The recipe deploy-and-release is now ship.');
    $out = $this->create($values + ['type' => 'ship', 'recipe' => 'ship']);
    $stored = $this->container->get('entity.repository')->loadEntityByUuid('bb_ticket', $out['id']);
    self::assertInstanceOf(BbTicketInterface::class, $stored);
    self::assertSame('ship', $stored->get('ticket_type')->entity?->label());
    self::assertSame('ship', $stored->get('recipe')->entity?->label());
  }

  /**
   * A caller without create access is refused.
   */
  public function testCallerWithoutCreateAccessFails(): void {
    $etm = $this->container->get('entity_type.manager');
    $etm->getStorage('user_role')->create(['id' => 'viewer', 'label' => 'Viewer'])->save();
    Role::load('viewer')->grantPermissions(['view bb_ticket', 'view bb_project'])->save();
    $this->container->get('current_user')->setAccount($this->account('reader', ['viewer']));
    $this->assertRefused([
      'title' => 'Denied',
      'workflow' => 'bb_work',
      'project' => $this->project->uuid(),
    ], 'may not create');
    self::assertEmpty($etm->getStorage('bb_ticket')->loadByProperties(['title' => 'Denied']));
  }

  /**
   * AC6: a contributor creates in every project of the workspace.
   */
  public function testCreatesInAnyPermittedProject(): void {
    $second = $this->project->createDuplicate();
    $second->set('key', 'TWO');
    $second->save();
    $this->container->get('current_user')->setAccount($this->rankedReader(['contributor']));

    foreach ([$this->project, $second] as $project) {
      $out = $this->create([
        'title' => 'Allowed',
        'workflow' => 'bb_work',
        'project' => $project->uuid(),
      ]);
      $stored = $this->container->get('entity.repository')->loadEntityByUuid('bb_ticket', $out['id']);
      self::assertInstanceOf(BbTicketInterface::class, $stored);
      self::assertSame($project->id(), $stored->get('project_id')->target_id);
    }
  }

  /**
   * AC6: a readable project without the create right is refused by name.
   *
   * The caller may create tickets elsewhere, so only this project's right
   * is missing.
   */
  public function testReadableProjectWithoutCreateRightIsRefused(): void {
    $this->project->set('key', 'TOOL')->save();
    $caller = $this->rankedReader(['member']);
    $elsewhere = $this->container->get('entity_type.manager')->getStorage('bb_workspace')
      ->create(['name' => 'elsewhere', 'slug' => 'elsewhere']);
    assert($elsewhere instanceof ContentEntityInterface);
    $elsewhere->save();
    $this->addMembership($elsewhere, $caller, ['contributor']);
    $this->container->get('current_user')->setAccount($caller);
    $before = $this->ticketCount();

    $this->assertRefused([
      'title' => 'Refused',
      'workflow' => 'bb_work',
      'project' => $this->project->uuid(),
    ], 'You may not create tickets in project TOOL: you lack the create-ticket right there.');
    self::assertSame($before, $this->ticketCount());
  }

  /**
   * A reader of the fixture project holding these workspace roles only.
   *
   * @param array<string> $workspace_roles
   *   Its workspace roles.
   */
  private function rankedReader(array $workspace_roles): UserInterface {
    $etm = $this->container->get('entity_type.manager');
    if ($etm->getStorage('user_role')->load('ranked') === NULL) {
      $etm->getStorage('user_role')->create(['id' => 'ranked', 'label' => 'Ranked'])->save();
      Role::load('ranked')->grantPermissions([
        'view bb_ticket', 'view bb_project', 'view bb_term', 'use text format bb_rich',
      ])->save();
    }
    $reader = $this->account('ranked-' . implode('-', $workspace_roles), ['ranked']);
    $this->addMembership($this->workspace, $reader, $workspace_roles);
    $team = $this->project->get('teams')->entity;
    assert($team instanceof ContentEntityInterface);
    $this->addMembership($team, $reader);
    $this->container->get('bb_core.workspace_read_scope')->reset();
    return $reader;
  }

  /**
   * The number of tickets, access-unchecked.
   */
  private function ticketCount(): int {
    return count($this->container->get('entity_type.manager')->getStorage('bb_ticket')
      ->getQuery()->accessCheck(FALSE)->execute());
  }

}
