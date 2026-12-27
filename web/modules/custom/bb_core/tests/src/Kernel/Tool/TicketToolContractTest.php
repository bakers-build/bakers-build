<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\Core\TypedData\DataDefinitionInterface;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinitionInterface;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * What API clients rely on: each ticket tool's served outputs and one result.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TicketToolContractTest extends BakersToolTestBase {

  use ForeignWorkspaceTrait;

  private const CREATED = 1577934245;

  private const NONE = [
    'conductor' => NULL,
    'priority' => NULL,
    'time_estimate' => NULL,
    'environments' => [],
    'referenced_tickets' => [],
    'blocked_by' => [],
    'milestone' => NULL,
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_environment');
    $this->container->get('router.builder')->rebuild();
    Role::load('skill_user')->grantPermissions(['create bb_ticket', 'view bb_environment', 'view bb_run'])->save();
    $this->project->set('key', 'K')->save();
  }

  /**
   * The served output definitions are the recorded ones, in any order.
   */
  #[DataProvider('providerTools')]
  public function testServedOutputs(string $tool): void {
    $definition = $this->container->get('plugin.manager.tool')->getDefinition($tool);
    $served = array_map($this->describe(...), $definition->getOutputDefinitions());
    ksort($served);
    $recorded = file_get_contents(dirname(__DIR__, 3) . "/fixtures/ticket_tools/$tool.json");
    self::assertIsString($recorded);
    self::assertSame(json_decode($recorded, TRUE), json_decode((string) json_encode($served), TRUE));
  }

  /**
   * The tools that return ticket fields.
   *
   * @return array<string, array{string}>
   *   One tool id per row.
   */
  public static function providerTools(): array {
    return [
      'read' => ['bakers_ticket_read'],
      'update' => ['bakers_ticket_update'],
      'create' => ['bakers_ticket_create'],
      'import' => ['bakers_ticket_import'],
      'list' => ['bakers_ticket_list'],
    ];
  }

  /**
   * Read returns every ticket field.
   */
  public function testReadResult(): void {
    [$ticket, $epic, $blocker, $conductor] = $this->fullTicket();
    $child = $this->ticket('Child', ['parent_id' => $ticket->id()]);
    $waiting = $this->ticket('Waiting', ['blocked_by' => [$ticket->id()]]);
    $ship = $this->ticket('Ship', [
      'ticket_type' => $this->term('type', 'ship')->id(),
      'referenced_tickets' => [$ticket->id()],
      'environments' => [$ticket->get('environments')->target_id],
    ]);
    $this->assertResult([
      'id' => $ticket->uuid(),
      'reviewers' => [$this->person($this->actor)],
      'assignee' => $this->person($this->actor),
      'identifier' => $ticket->getIdentifier(),
      'title' => 'Full',
      'url' => $this->url($ticket),
      'origin' => 'https://issues.test/1',
      'created' => date('c', self::CREATED),
      'changed' => date('c', (int) $this->reload($ticket)->get('changed')->value),
      'import' => [
        'by' => $this->person($this->actor),
        'at' => date('c', self::CREATED + 1),
        'author' => 'Jane Former',
      ],
      'state' => 'qualification',
      'workflow' => 'bb_work',
      'description' => "## Goal\n",
      'type' => 'feature',
      'recipe' => 'matt',
      'labels' => ['ui'],
      'links' => [['uri' => 'https://example.test/mr/1', 'title' => 'MR']],
      'project' => $this->project->uuid(),
      'branch_name' => 'release/2.0',
      'base_branch' => 'develop',
      'target_branch' => 'develop',
      'conductor' => $conductor,
      'priority' => 2,
      'time_estimate' => 3600,
      'frozen' => TRUE,
      'metrics' => [['name' => 'stars', 'value' => 4.0, 'unit' => NULL]],
      'blocked_by' => [$this->row($blocker)],
      'parent' => $this->row($epic),
      'children' => [$this->row($child)],
      'blocks' => [$this->row($waiting)],
      'deployments' => [['identifier' => $ship->getIdentifier(), 'environments' => ['production']]],
      'milestone' => NULL,
      'comments' => [],
      'comment_facets' => ['type' => [], 'author' => []],
    ], 'bakers_ticket_read', ['ticket' => $ticket->uuid()]);
  }

  /**
   * Update returns the saved values.
   */
  public function testUpdateResult(): void {
    [$ticket, $epic, $blocker, $conductor] = $this->fullTicket();
    $this->assertResult([
      'links' => [['uri' => 'https://example.test/mr/1', 'title' => 'MR']],
      'reviewers' => [$this->person($this->actor)],
      'assignee' => $this->person($this->actor),
      'identifier' => $ticket->getIdentifier(),
      'title' => 'Renamed',
      'description' => "## Goal\n",
      'conductor' => $conductor,
      'labels' => ['ui'],
      'frozen' => TRUE,
      'priority' => 2,
      'time_estimate' => 3600,
      'origin' => 'https://issues.test/1',
      'environments' => ['production'],
      'referenced_tickets' => [$blocker->getIdentifier()],
      'blocked_by' => [$this->row($blocker)],
      'base_branch' => 'develop',
      'parent' => $this->row($epic),
      'milestone' => NULL,
    ], 'bakers_ticket_update', ['ticket' => $ticket->uuid(), 'title' => 'Renamed']);
    $bare = $this->ticket('Bare');
    $this->assertResult(self::NONE + [
      'links' => [],
      'reviewers' => [],
      'assignee' => NULL,
      'identifier' => $bare->getIdentifier(),
      'title' => 'Bare',
      'description' => NULL,
      'labels' => [],
      'frozen' => FALSE,
      'origin' => NULL,
      'base_branch' => 'main',
      'parent' => NULL,
    ], 'bakers_ticket_update', ['ticket' => $bare->uuid(), 'title' => 'Bare']);
  }

  /**
   * Create returns the new ticket's location, branches and people.
   */
  public function testCreateResult(): void {
    $epic = $this->ticket('Epic');
    $out = $this->outputs($this->runTool('bakers_ticket_create', [
      'title' => 'New',
      'workflow' => 'bb_work',
      'project' => 'K',
      'parent' => $epic->getIdentifier(),
      'base_branch' => 'develop',
      'branch_name' => 'release/2.0',
      'origin' => 'https://issues.test/1',
      'assignee' => $this->actor->uuid(),
      'reviewers' => [$this->actor->uuid()],
    ]));
    $ticket = $this->stored($out['id']);
    $this->assertSameValues([
      'id' => $ticket->uuid(),
      'identifier' => $ticket->getIdentifier(),
      'title' => 'New',
      'origin' => 'https://issues.test/1',
      'state' => 'qualification',
      'branch_name' => 'release/2.0',
      'base_branch' => 'develop',
      'parent' => $this->row($epic),
      'reviewers' => [$this->person($this->actor)],
      'assignee' => $this->person($this->actor),
      'url' => $this->url($ticket),
    ], $out);
  }

  /**
   * Import returns the same location and people, the times and the number.
   */
  public function testImportResult(): void {
    $this->addMembership($this->workspace, $this->actor, ['lead']);
    $out = $this->outputs($this->runTool('bakers_ticket_import', [
      'title' => 'Old',
      'workflow' => 'bb_work',
      'project' => 'K',
      'origin' => 'https://issues.test/1',
      'created' => date('c', self::CREATED),
      'number' => 1945,
      'state' => 'working',
      'branch_name' => 'release/2.0',
      'assignee' => $this->actor->uuid(),
      'reviewers' => [$this->actor->uuid()],
      'blocked_by' => ['NOPE-1'],
    ]));
    $ticket = $this->stored($out['id']);
    $this->assertSameValues([
      'id' => $ticket->uuid(),
      'identifier' => 'K-1945',
      'title' => 'Old',
      'origin' => 'https://issues.test/1',
      'state' => 'working',
      'branch_name' => 'release/2.0',
      'reviewers' => [$this->person($this->actor)],
      'assignee' => $this->person($this->actor),
      'url' => $this->url($ticket),
      'number' => 1945,
      'created' => date('c', self::CREATED),
      'changed' => date('c', self::CREATED),
      'ignored_references' => ['NOPE-1'],
    ], $out);
  }

  /**
   * List returns a row per ticket, its parent as a UUID.
   */
  public function testListResult(): void {
    [$ticket, $epic] = $this->fullTicket();
    $out = $this->outputs($this->runTool('bakers_ticket_list', ['project' => $this->project->uuid()]));
    self::assertNull($out['next_offset']);
    $rows = array_column($out['tickets'], NULL, 'id');
    $stored = $this->reload($ticket);
    $this->assertSameValues([
      'id' => $ticket->uuid(),
      'identifier' => $ticket->getIdentifier(),
      'title' => 'Full',
      'url' => $this->url($ticket),
      'origin' => 'https://issues.test/1',
      'state' => 'qualification',
      'links' => [['uri' => 'https://example.test/mr/1', 'title' => 'MR']],
      'labels' => ['ui'],
      'frozen' => TRUE,
      'frozen_at' => date('c', (int) $stored->getFrozenAt()),
      'parent' => $epic->uuid(),
      'closed' => FALSE,
      'ticket_type' => 'feature',
      'changed' => date('c', (int) $stored->get('changed')->value),
      'active_run' => NULL,
    ], $rows[$ticket->uuid()]);
  }

  /**
   * A refused create or import leaves neither a ticket nor a new term.
   */
  #[DataProvider('providerCreatingTools')]
  public function testRefusedCreateLeavesNoTerm(string $tool): void {
    $this->addMembership($this->workspace, $this->actor, ['lead']);
    Role::load('skill_user')->grantPermissions(['create terms in recipe'])->save();
    $result = $this->runTool($tool, array_filter([
      'title' => str_repeat('x', 300),
      'workflow' => 'bb_work',
      'project' => 'K',
      'recipe' => 'brand-new',
      'origin' => 'https://issues.test/1',
      'created' => $tool === 'bakers_ticket_import' ? date('c', self::CREATED) : NULL,
    ]));
    $this->assertFailure($result, 'title');
    foreach (['bb_ticket', 'bb_term'] as $type) {
      self::assertSame([], $this->container->get('entity_type.manager')->getStorage($type)->loadMultiple(), $type);
    }
  }

  /**
   * The tools that create a ticket.
   *
   * @return array<string, array{string}>
   *   One tool id per row.
   */
  public static function providerCreatingTools(): array {
    return ['create' => ['bakers_ticket_create'], 'import' => ['bakers_ticket_import']];
  }

  /**
   * A ticket with every output field filled.
   *
   * @return array{0: \Drupal\bb_core\Entity\BbTicketInterface, 1: \Drupal\bb_core\Entity\BbTicketInterface, 2: \Drupal\bb_core\Entity\BbTicketInterface, 3: string|null}
   *   The ticket, its parent, its blocker and its conductor's UUID.
   */
  private function fullTicket(): array {
    $epic = $this->ticket('Epic');
    $blocker = $this->ticket('Blocker');
    $conductor = $this->entity('bb_conductor', [
      'conductor_id' => 'runner',
      'label' => 'runner',
      'owner_user_id' => $this->actor->id(),
      'active' => TRUE,
      'status' => 'online',
      'project_id' => $this->project->id(),
    ]);
    $ticket = $this->ticket('Full', [
      'description' => ['value' => "## Goal\n", 'format' => 'bb_rich'],
      'ticket_type' => $this->term('type', 'feature')->id(),
      'recipe' => $this->term('recipe', 'matt')->id(),
      'labels' => [$this->term('label', 'ui')->id()],
      'links' => [['uri' => 'https://example.test/mr/1', 'title' => 'MR']],
      'origin' => 'https://issues.test/1',
      'created' => self::CREATED,
      'imported_by' => $this->actor->id(),
      'imported_at' => self::CREATED + 1,
      'imported_author' => 'Jane Former',
      'branch_name' => 'release/2.0',
      'base_branch_override' => 'develop',
      'conductor_id' => $conductor->id(),
      'assignee_user_id' => $this->actor->id(),
      'reviewers' => [$this->actor->id()],
      'priority' => 2,
      'time_estimate' => 3600,
      'frozen' => TRUE,
      'metrics' => [['name' => 'stars', 'value' => '4', 'unit' => NULL]],
      'environments' => [$this->entity('bb_environment', ['name' => 'production', 'project_id' => $this->project->id()])->id()],
      'referenced_tickets' => [$blocker->id()],
      'blocked_by' => [$blocker->id()],
      'parent_id' => $epic->id(),
    ]);
    return [$ticket, $epic, $blocker, $conductor->uuid()];
  }

  /**
   * Runs the tool and compares its whole result.
   *
   * @param array<string, mixed> $expected
   *   The expected outputs.
   * @param string $tool
   *   The tool id.
   * @param array<string, mixed> $values
   *   The inputs.
   */
  private function assertResult(array $expected, string $tool, array $values): void {
    $this->assertSameValues($expected, $this->outputs($this->runTool($tool, $values)));
  }

  /**
   * Compares keys, types and values, in any top-level order.
   *
   * @param array<string, mixed> $expected
   *   The expected values.
   * @param array<string, mixed> $actual
   *   The returned values.
   */
  private function assertSameValues(array $expected, array $actual): void {
    ksort($expected);
    ksort($actual);
    self::assertSame($expected, $actual);
  }

  /**
   * The stored ticket of this UUID.
   */
  private function stored(string $uuid): BbTicketInterface {
    $ticket = $this->container->get('entity.repository')->loadEntityByUuid('bb_ticket', $uuid);
    self::assertInstanceOf(BbTicketInterface::class, $ticket);
    return $ticket;
  }

  /**
   * The ticket's absolute URL.
   */
  private function url(BbTicketInterface $ticket): string {
    return $ticket->toUrl()->setAbsolute()->toString();
  }

  /**
   * A related ticket as the tools return it.
   *
   * @return array{identifier: string, title: string, state: string}
   *   Its identifier, title and state.
   */
  private function row(BbTicketInterface $ticket): array {
    return ['identifier' => $ticket->getIdentifier(), 'title' => $ticket->getTitle(), 'state' => 'qualification'];
  }

  /**
   * An account as the tools return it to a caller who may not see its mail.
   *
   * @return array<string, mixed>
   *   The person.
   */
  private function person(UserInterface $account): array {
    return [
      'uuid' => $account->uuid(),
      'name' => $account->getDisplayName(),
      'mail' => NULL,
      'service_account' => FALSE,
    ];
  }

  /**
   * An output definition as comparable data.
   *
   * @return array<string, mixed>
   *   Its type, wording, flags, constraints and nested definitions.
   */
  private function describe(DataDefinitionInterface $definition): array {
    assert($definition instanceof OutputDefinitionInterface);
    $described = [
      'type' => $definition->getDataType(),
      'label' => (string) $definition->getLabel(),
      'description' => (string) $definition->getDescription(),
      'required' => $definition->isRequired(),
      'nullable' => $definition->isNullable(),
      'constraints' => $definition->getConstraints(),
    ];
    if ($definition instanceof MapOutputDefinition) {
      $described['properties'] = array_map($this->describe(...), $definition->getPropertyDefinitions());
      ksort($described['properties']);
    }
    if ($definition instanceof ListOutputDefinition) {
      $described['item'] = $this->describe($definition->getItemDefinition());
    }
    return $described;
  }

}
