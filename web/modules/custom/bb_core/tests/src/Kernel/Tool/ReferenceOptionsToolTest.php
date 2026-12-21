<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Offers the values a ticket field's own selection handler accepts.
 *
 * The actor belongs to two workspaces; a ticket of the first offers only the
 * first workspace's accounts as assignee or reviewer.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ReferenceOptionsToolTest extends BakersToolTestBase {

  use ForeignWorkspaceTrait;

  /**
   * A ticket of the actor's first workspace.
   */
  private BbTicketInterface $north;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->member('north-dev');
    $this->member('north-blocked')->block()->save();
    // A second workspace the actor belongs to as well, with its own member.
    $south = $this->entity('bb_workspace', ['name' => 'south', 'slug' => 'south']);
    $this->addMembership($south, $this->actor, ['contributor']);
    $this->addMembership($south, $this->account('south-dev', ['skill_user']), ['contributor']);
    $this->north = $this->ticket('NORTH-1');
    $this->container->get('bb_core.workspace_read_scope')->reset();
  }

  /**
   * Only active members of the ticket's workspace.
   */
  public function testOffersOnlyTheTicketWorkspace(): void {
    foreach (['assignee_user_id', 'reviewers'] as $field) {
      $outputs = $this->outputs($this->runTool('bakers_reference_options', [
        'ticket' => $this->north->getIdentifier(),
        'field' => $field,
      ]));
      self::assertSame('user', $outputs['target_type']);
      self::assertSame(['actor', 'north-dev'], $this->labels($outputs), $field);
      self::assertSame($this->actor->uuid(), $outputs['options'][0]['uuid']);
    }
  }

  /**
   * The default field is the assignee; a project host offers the same set.
   */
  public function testProjectHostAndQuery(): void {
    $project = $this->outputs($this->runTool('bakers_reference_options', ['project' => $this->project->uuid()]));
    self::assertSame(['actor', 'north-dev'], $this->labels($project));
    $narrowed = $this->outputs($this->runTool('bakers_reference_options', [
      'project' => $this->project->uuid(),
      'query' => 'dev',
    ]));
    self::assertSame(['north-dev'], $this->labels($narrowed));
    $limited = $this->outputs($this->runTool('bakers_reference_options', [
      'ticket' => $this->north->getIdentifier(),
      'limit' => 1,
    ]));
    self::assertCount(1, $limited['options']);
  }

  /**
   * Hosts and fields the tool cannot answer for are refused.
   */
  public function testRefusals(): void {
    $run = fn (array $values) => $this->runTool('bakers_reference_options', $values);
    $ticket = $this->north->getIdentifier();
    $project = $this->project->uuid();
    $this->assertFailure($run([]), 'Give either ticket or project.');
    $this->assertFailure($run(['ticket' => $ticket, 'project' => $project]), 'Give either ticket or project.');
    // Only fields whose handler scopes to the ticket's workspace; the user
    // references with core's handler would list the whole instance.
    foreach (['title', 'imported_by', 'owner_user_id', 'parent_id'] as $field) {
      $this->assertFailure($run(['ticket' => $ticket, 'field' => $field]), "$field is not offered; use assignee_user_id or reviewers.");
    }
    $this->assertFailure($run(['ticket' => $ticket, 'limit' => 101]), 'limit must be 1-100.');
    // A stranger can read neither the ticket nor the project.
    $this->foreignWorkspace();
    $this->assertFailure($run(['ticket' => $ticket]), "Ticket $ticket does not exist or is not readable.");
    $this->assertFailure($run(['project' => $project]), 'does not exist or is not readable.');
  }

  /**
   * An account that administers users sees all accounts but Anonymous.
   */
  public function testBypassOffersNoAnonymous(): void {
    $anonymous = $this->entity('user', ['uid' => 0, 'name' => '', 'status' => 0]);
    Role::load('skill_user')->grantPermission('administer users')->save();
    foreach (['assignee_user_id', 'reviewers'] as $field) {
      $outputs = $this->outputs($this->runTool('bakers_reference_options', [
        'ticket' => $this->north->getIdentifier(),
        'field' => $field,
      ]));
      self::assertNotContains($anonymous->uuid(), array_column($outputs['options'], 'uuid'), $field);
      self::assertContains('south-dev', $this->labels($outputs), $field);
    }
  }

  /**
   * A host whose workspace does not resolve is refused, never answered for all.
   */
  public function testHostWithoutWorkspace(): void {
    Role::load('skill_user')->grantPermission('administer bakers')->save();
    $orphan = $this->entity('bb_project', ['name' => 'orphan']);
    $this->assertFailure(
      $this->runTool('bakers_reference_options', ['project' => $orphan->uuid()]),
      'The ticket has no workspace.',
    );
  }

  /**
   * A contributor of the actor's first workspace.
   */
  private function member(string $name): UserInterface {
    $account = $this->account($name, ['skill_user']);
    $this->addMembership($this->workspace, $account, ['contributor']);
    return $account;
  }

  /**
   * The option labels, sorted.
   *
   * @param array<string, mixed> $outputs
   *   The tool outputs.
   *
   * @return list<string>
   *   The labels.
   */
  private function labels(array $outputs): array {
    $labels = array_column($outputs['options'], 'label');
    sort($labels);
    return $labels;
  }

}
