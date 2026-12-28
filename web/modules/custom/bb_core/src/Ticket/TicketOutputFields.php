<?php

declare(strict_types=1);

namespace Drupal\bb_core\Ticket;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;

/**
 * The ticket fields the ticket tools return: which, in what order, described.
 *
 * TicketPayload holds the values under the same names.
 */
final class TicketOutputFields {

  private const READ = 'bakers_ticket_read';
  private const UPDATE = 'bakers_ticket_update';
  private const CREATE = 'bakers_ticket_create';
  private const IMPORT = 'bakers_ticket_import';
  private const LIST = 'bakers_ticket_list';

  /**
   * Field names by tool, in output order.
   */
  private const TOOLS = [
    self::READ => [
      'id', 'reviewers', 'assignee', 'identifier', 'title', 'url', 'origin',
      'created', 'changed', 'import', 'state', 'workflow', 'description',
      'type', 'recipe', 'labels', 'links', 'project', 'branch_name',
      'base_branch', 'target_branch', 'conductor', 'priority',
      'time_estimate', 'frozen', 'metrics', 'blocked_by', 'parent',
      'children', 'blocks', 'deployments', 'milestone',
    ],
    self::UPDATE => [
      'links', 'reviewers', 'assignee', 'identifier', 'title', 'description',
      'conductor', 'labels', 'frozen', 'priority', 'time_estimate', 'origin',
      'environments', 'referenced_tickets', 'blocked_by', 'base_branch',
      'parent', 'milestone',
    ],
    self::CREATE => [
      'id', 'identifier', 'title', 'origin', 'state', 'branch_name',
      'base_branch', 'parent', 'reviewers', 'assignee', 'url',
    ],
    self::IMPORT => [
      'id', 'identifier', 'title', 'origin', 'state', 'branch_name',
      'reviewers', 'assignee', 'url', 'number', 'created', 'changed',
    ],
    self::LIST => [
      'id', 'identifier', 'title', 'url', 'origin', 'state', 'links',
      'labels', 'frozen', 'frozen_at', 'parent', 'closed', 'ticket_type',
      'changed',
    ],
  ];

  /**
   * The values this tool returns, in its order.
   *
   * @param string $tool
   *   The tool id.
   * @param array<string, mixed> $payload
   *   A `full` ticket projection.
   *
   * @return array<string, mixed>
   *   Values keyed by output name.
   */
  public static function pick(string $tool, array $payload): array {
    $values = [];
    foreach (self::TOOLS[$tool] as $name) {
      $values[$name] = $payload[$name];
    }
    return $values;
  }

  /**
   * The output definitions of this tool's ticket fields.
   *
   * @return array<string, \Drupal\tool\TypedData\OutputDefinitionInterface>
   *   Definitions keyed by output name; none for any other tool.
   */
  public static function definitions(string $tool): array {
    if (!isset(self::TOOLS[$tool])) {
      return [];
    }
    $table = self::ownWording($tool) + self::table();
    $definitions = [];
    foreach (self::TOOLS[$tool] as $name) {
      $definitions[$name] = $table[$name];
    }
    return $definitions;
  }

  /**
   * Every field as most tools describe it.
   *
   * @return array<string, \Drupal\tool\TypedData\OutputDefinitionInterface>
   *   Definitions keyed by output name.
   */
  private static function table(): array {
    return [
      'id' => new OutputDefinition('string', new TranslatableMarkup('UUID'), new TranslatableMarkup('The ticket UUID.'), nullable: TRUE),
      'identifier' => new OutputDefinition('string', new TranslatableMarkup('Identifier'), new TranslatableMarkup('The ticket identifier, e.g. BAKERS-15.'), nullable: TRUE),
      'number' => new OutputDefinition('integer', new TranslatableMarkup('Number'), new TranslatableMarkup('The ticket number in the project.'), nullable: TRUE),
      'title' => new OutputDefinition('string', new TranslatableMarkup('Title'), new TranslatableMarkup('The ticket title.'), nullable: TRUE),
      'url' => new OutputDefinition('string', new TranslatableMarkup('Url'), new TranslatableMarkup('The absolute canonical ticket URL.')),
      'origin' => new OutputDefinition('string', new TranslatableMarkup('Origin'), new TranslatableMarkup('The stored origin, null when absent or unreadable.'), nullable: TRUE),
      'created' => new OutputDefinition('string', new TranslatableMarkup('Created'), new TranslatableMarkup('When the ticket was created, ISO 8601; for an import, the source time.'), nullable: TRUE),
      'changed' => new OutputDefinition('string', new TranslatableMarkup('Changed'), new TranslatableMarkup('When the ticket last changed, ISO 8601.'), nullable: TRUE),
      'import' => new MapOutputDefinition(new TranslatableMarkup('Import'), new TranslatableMarkup('Who imported the ticket and when, null when it was not imported.'), nullable: TRUE, property_definitions: [
        'by' => self::person(new TranslatableMarkup('By'), new TranslatableMarkup('The importing account.'), TRUE),
        'at' => new OutputDefinition('string', new TranslatableMarkup('At'), new TranslatableMarkup('When it was imported, ISO 8601.')),
        'author' => new OutputDefinition('string', new TranslatableMarkup('Author'), new TranslatableMarkup('The original author kept as text when not a workspace member, else null.'), nullable: TRUE),
      ]),
      'state' => new OutputDefinition('string', new TranslatableMarkup('State'), new TranslatableMarkup('The workflow state id.'), nullable: TRUE),
      'workflow' => new OutputDefinition('string', new TranslatableMarkup('Workflow'), new TranslatableMarkup('The workflow id.'), nullable: TRUE),
      'closed' => new OutputDefinition('boolean', new TranslatableMarkup('Closed'), new TranslatableMarkup('Whether the ticket is closed.'), nullable: TRUE),
      'description' => new OutputDefinition('string', new TranslatableMarkup('Description'), new TranslatableMarkup('The Markdown description.'), constraints: ['MediaType' => ['type' => 'text/markdown']], nullable: TRUE),
      'type' => new OutputDefinition('string', new TranslatableMarkup('Type'), new TranslatableMarkup('The ticket type name.'), nullable: TRUE),
      'ticket_type' => new OutputDefinition('string', new TranslatableMarkup('Ticket type'), new TranslatableMarkup('The ticket type name, e.g. bug; null when unset.'), nullable: TRUE),
      'recipe' => new OutputDefinition('string', new TranslatableMarkup('Recipe'), new TranslatableMarkup('The recipe name.'), nullable: TRUE),
      'labels' => new ListOutputDefinition(
        new TranslatableMarkup('Labels'),
        new TranslatableMarkup('The label names.'),
        item_definition: new OutputDefinition('string', new TranslatableMarkup('Label'), new TranslatableMarkup('A label name.')),
      ),
      'links' => self::links(new TranslatableMarkup('The ticket links.')),
      'project' => new OutputDefinition('string', new TranslatableMarkup('Project'), new TranslatableMarkup('The project UUID.'), nullable: TRUE),
      'branch_name' => new OutputDefinition('string', new TranslatableMarkup('Branch name'), new TranslatableMarkup('The ticket’s git branch.'), nullable: TRUE),
      'base_branch' => new OutputDefinition('string', new TranslatableMarkup('Base branch'), new TranslatableMarkup('The branch the ticket’s work is based on.'), nullable: TRUE),
      'target_branch' => new OutputDefinition('string', new TranslatableMarkup('Target branch'), new TranslatableMarkup('The branch the ticket’s work merges into: a deployment’s environment branch, else the base branch.'), nullable: TRUE),
      'conductor' => new OutputDefinition('string', new TranslatableMarkup('Conductor'), new TranslatableMarkup('The assigned conductor UUID.'), nullable: TRUE),
      'reviewers' => self::reviewers(new TranslatableMarkup('The readable reviewers.')),
      'assignee' => self::person(new TranslatableMarkup('Assignee'), new TranslatableMarkup('The saved account.'), TRUE),
      'priority' => new OutputDefinition('integer', new TranslatableMarkup('Priority'), new TranslatableMarkup('1 High, 2 Medium, 3 Low; null for none.'), nullable: TRUE),
      'time_estimate' => new OutputDefinition('integer', new TranslatableMarkup('Time estimate'), new TranslatableMarkup('Estimated effort in seconds; null for none.'), nullable: TRUE),
      'frozen' => new OutputDefinition('boolean', new TranslatableMarkup('Frozen'), new TranslatableMarkup('Whether the ticket is frozen for a release batch.'), nullable: TRUE),
      'frozen_at' => new OutputDefinition('string', new TranslatableMarkup('Frozen at'), new TranslatableMarkup('When the ticket was frozen, ISO 8601; null when not frozen.'), nullable: TRUE),
      'metrics' => new ListOutputDefinition(new TranslatableMarkup('Metrics'), new TranslatableMarkup('The ticket’s metric rows; null when not readable.'), nullable: TRUE, item_definition: new MapOutputDefinition(new TranslatableMarkup('Metric'), new TranslatableMarkup('One metric row.'), property_definitions: [
        'name' => new OutputDefinition('string', new TranslatableMarkup('Name'), new TranslatableMarkup('The metric name.')),
        'value' => new OutputDefinition('float', new TranslatableMarkup('Value'), new TranslatableMarkup('The numeric value.')),
        'unit' => new OutputDefinition('string', new TranslatableMarkup('Unit'), new TranslatableMarkup('The unit.'), required: FALSE, nullable: TRUE),
      ])),
      'environments' => new ListOutputDefinition(
        new TranslatableMarkup('Environments'),
        new TranslatableMarkup('The saved environment names.'),
        item_definition: new OutputDefinition('string', new TranslatableMarkup('Environment'), new TranslatableMarkup('One environment name.')),
      ),
      'referenced_tickets' => new ListOutputDefinition(
        new TranslatableMarkup('Referenced tickets'),
        new TranslatableMarkup('The saved referenced ticket identifiers.'),
        item_definition: new OutputDefinition('string', new TranslatableMarkup('Ticket'), new TranslatableMarkup('One ticket identifier.')),
      ),
      'blocked_by' => new ListOutputDefinition(
        new TranslatableMarkup('Blocked by'),
        new TranslatableMarkup('The readable tickets this one waits for; unreadable blockers are omitted.'),
        item_definition: self::ticket(new TranslatableMarkup('Blocker'), new TranslatableMarkup('One blocking ticket.')),
      ),
      'parent' => self::ticket(new TranslatableMarkup('Parent'), new TranslatableMarkup('The readable parent ticket, null when none.'), TRUE),
      'children' => new ListOutputDefinition(
        new TranslatableMarkup('Children'),
        new TranslatableMarkup('The readable sub-tickets, by priority then age.'),
        item_definition: self::ticket(new TranslatableMarkup('Child'), new TranslatableMarkup('One sub-ticket.')),
      ),
      'blocks' => new ListOutputDefinition(
        new TranslatableMarkup('Blocks'),
        new TranslatableMarkup('The readable tickets waiting for this one, oldest first.'),
        item_definition: self::ticket(new TranslatableMarkup('Blocked ticket'), new TranslatableMarkup('One ticket this one blocks.')),
      ),
      'milestone' => new MapOutputDefinition(new TranslatableMarkup('Milestone'), new TranslatableMarkup('The readable milestone the ticket works towards, its own or the nearest ancestor’s; null when none.'), nullable: TRUE, property_definitions: [
        'uuid' => new OutputDefinition('string', new TranslatableMarkup('UUID'), new TranslatableMarkup('The milestone UUID.')),
        'name' => new OutputDefinition('string', new TranslatableMarkup('Name'), new TranslatableMarkup('The milestone name.')),
        'date' => new OutputDefinition('string', new TranslatableMarkup('Date'), new TranslatableMarkup('The planned day, YYYY-MM-DD.'), nullable: TRUE),
        'inherited' => new OutputDefinition('boolean', new TranslatableMarkup('Inherited'), new TranslatableMarkup('Whether an ancestor holds it, not the ticket itself.')),
      ]),
      'deployments' => new ListOutputDefinition(new TranslatableMarkup('Deployments'), new TranslatableMarkup('The viewable ship tickets whose referenced tickets contain this ticket, oldest first; empty when none does.'), item_definition: new MapOutputDefinition(new TranslatableMarkup('Deployment'), new TranslatableMarkup('One ship ticket.'), property_definitions: [
        'identifier' => new OutputDefinition('string', new TranslatableMarkup('Identifier'), new TranslatableMarkup('The ship ticket identifier.'), nullable: TRUE),
        'environments' => new ListOutputDefinition(
          new TranslatableMarkup('Environments'),
          new TranslatableMarkup('The environment names the deployment targets.'),
          item_definition: new OutputDefinition('string', new TranslatableMarkup('Environment'), new TranslatableMarkup('An environment name.')),
        ),
      ])),
    ];
  }

  /**
   * The fields a tool describes in its own words.
   *
   * @return array<string, \Drupal\tool\TypedData\OutputDefinitionInterface>
   *   Definitions keyed by output name.
   */
  private static function ownWording(string $tool): array {
    $created = [
      'id' => new OutputDefinition('string', new TranslatableMarkup('UUID'), new TranslatableMarkup('The new ticket.'), nullable: TRUE),
      'identifier' => new OutputDefinition('string', new TranslatableMarkup('Identifier'), new TranslatableMarkup('The ticket identifier, e.g. BAKERS-15.'), nullable: TRUE),
      'title' => new OutputDefinition('string', new TranslatableMarkup('Title'), new TranslatableMarkup('The saved ticket title.'), nullable: TRUE),
      'origin' => new OutputDefinition('string', new TranslatableMarkup('Origin'), new TranslatableMarkup('The stored origin, null when absent or not readable.'), nullable: TRUE),
      'url' => new OutputDefinition('string', new TranslatableMarkup('URL'), new TranslatableMarkup('The ticket’s absolute URL, to link it.')),
      'reviewers' => self::reviewers(new TranslatableMarkup('The readable reviewers added.')),
    ];
    return match ($tool) {
      self::UPDATE => [
        'title' => new OutputDefinition('string', new TranslatableMarkup('Title'), new TranslatableMarkup('The saved title.'), nullable: TRUE),
        'description' => new OutputDefinition('string', new TranslatableMarkup('Description'), new TranslatableMarkup('The saved description as Markdown source.'), nullable: TRUE),
        'conductor' => new OutputDefinition('string', new TranslatableMarkup('Conductor'), new TranslatableMarkup('The saved conductor UUID.'), nullable: TRUE),
        'labels' => new ListOutputDefinition(
          new TranslatableMarkup('Labels'),
          new TranslatableMarkup('The saved label names.'),
          item_definition: new OutputDefinition('string', new TranslatableMarkup('Label'), new TranslatableMarkup('One label name.')),
        ),
        'links' => self::links(new TranslatableMarkup('The saved links.')),
        'frozen' => new OutputDefinition('boolean', new TranslatableMarkup('Frozen'), new TranslatableMarkup('Whether the ticket is frozen.'), nullable: TRUE),
        'origin' => new OutputDefinition('string', new TranslatableMarkup('Origin'), new TranslatableMarkup('The saved origin URL, null when absent or not readable.'), nullable: TRUE),
      ],
      self::CREATE => $created + [
        'state' => new OutputDefinition('string', new TranslatableMarkup('State'), new TranslatableMarkup('The initial state id.'), nullable: TRUE),
      ],
      self::IMPORT => $created + [
        'state' => new OutputDefinition('string', new TranslatableMarkup('State'), new TranslatableMarkup('The stored state id.'), nullable: TRUE),
        'created' => new OutputDefinition('string', new TranslatableMarkup('Created'), new TranslatableMarkup('The stored creation time, ISO 8601.'), nullable: TRUE),
        'changed' => new OutputDefinition('string', new TranslatableMarkup('Changed'), new TranslatableMarkup('The stored change time, ISO 8601.'), nullable: TRUE),
      ],
      self::LIST => [
        'parent' => new OutputDefinition('string', new TranslatableMarkup('Parent'), new TranslatableMarkup('The parent ticket’s UUID; null when absent or not readable.'), nullable: TRUE),
      ],
      default => [],
    };
  }

  /**
   * A related ticket: identifier, title and state.
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  private static function ticket(TranslatableMarkup $label, TranslatableMarkup $description, bool $nullable = FALSE): MapOutputDefinition {
    return new MapOutputDefinition($label, $description, nullable: $nullable, property_definitions: [
      'identifier' => new OutputDefinition('string', new TranslatableMarkup('Identifier'), new TranslatableMarkup('The ticket identifier, e.g. BAKERS-15.'), nullable: TRUE),
      'title' => new OutputDefinition('string', new TranslatableMarkup('Title'), new TranslatableMarkup('The ticket title.'), nullable: TRUE),
      'state' => new OutputDefinition('string', new TranslatableMarkup('State'), new TranslatableMarkup('The ticket’s workflow state id.'), nullable: TRUE),
    ]);
  }

  /**
   * An account: UUID, name, mail and whether it is a service account.
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  private static function person(TranslatableMarkup $label, TranslatableMarkup $description, bool $nullable = FALSE): MapOutputDefinition {
    return new MapOutputDefinition($label, $description, nullable: $nullable, property_definitions: [
      'uuid' => new OutputDefinition('string', new TranslatableMarkup('UUID'), new TranslatableMarkup('The user UUID.')),
      'name' => new OutputDefinition('string', new TranslatableMarkup('Name'), new TranslatableMarkup('The display name.')),
      'mail' => new OutputDefinition('string', new TranslatableMarkup('Mail'), new TranslatableMarkup('The e-mail address, null without mail view access.'), nullable: TRUE),
      'service_account' => new OutputDefinition('boolean', new TranslatableMarkup('Service account'), new TranslatableMarkup('Whether the account is a workspace service account, not a person.')),
    ]);
  }

  /**
   * The reviewers.
   */
  private static function reviewers(TranslatableMarkup $description): ListOutputDefinition {
    return new ListOutputDefinition(
      new TranslatableMarkup('Reviewers'),
      $description,
      item_definition: self::person(new TranslatableMarkup('Reviewer'), new TranslatableMarkup('The saved account.')),
    );
  }

  /**
   * The links.
   */
  private static function links(TranslatableMarkup $description): ListOutputDefinition {
    return new ListOutputDefinition(new TranslatableMarkup('Links'), $description, item_definition: new MapOutputDefinition(new TranslatableMarkup('Link'), new TranslatableMarkup('One link.'), property_definitions: [
      'uri' => new OutputDefinition('string', new TranslatableMarkup('URI'), new TranslatableMarkup('The link target.')),
      'title' => new OutputDefinition('string', new TranslatableMarkup('Title'), new TranslatableMarkup('The link text.')),
    ]));
  }

}
