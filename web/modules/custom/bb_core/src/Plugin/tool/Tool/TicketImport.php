<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\TicketWriteBudget;
use Drupal\bb_core\Workflow\TypeWorkflows;
use Drupal\bb_core\Workspace\WorkspaceProvisioner;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\og\Og;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListInputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\user\UserInterface;

/**
 * Imports a ticket from another system with its original times and number.
 */
#[Tool(
  id: 'bakers_ticket_import',
  label: new TranslatableMarkup('Import a ticket'),
  description: new TranslatableMarkup('Imports one ticket from another system into a project; only a lead of the project’s workspace may. Takes the create tool’s inputs and rules except base_branch, plus the required origin URL and created time, an optional changed time, state, author and number. created and changed are ISO 8601 date-times with offset, not in the future, changed not before created. state is any state of the workflow. author (e-mail or username) owns the ticket when they are a member of the workspace; otherwise the importer owns it and the author is kept as text. number keeps the source number (ABC-17 becomes <project key>-17); a taken number creates nothing and names the ticket holding it; without it the next number is used. Parent and blockers may be tickets of the project in any state; one that does not resolve is ignored and listed. An import sends no mail, writes no activity and starts no run.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  permission: 'view bb_ticket',
  input_definitions: [
    'title' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Title'),
      description: new TranslatableMarkup('The ticket title, stored verbatim.'),
      constraints: ['NotBlank' => []],
    ),
    'workflow' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Workflow'),
      description: new TranslatableMarkup('The workflow id, e.g. bb_work.'),
      constraints: ['NotBlank' => []],
    ),
    'project' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Project'),
      description: new TranslatableMarkup('Project identifier prefix (e.g. BAKERS) or UUID.'),
      constraints: ['NotBlank' => []],
    ),
    'description' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Description'),
      description: new TranslatableMarkup('Markdown source; raw HTML is stripped.'),
      required: FALSE,
      constraints: ['MediaType' => ['type' => 'text/markdown']],
    ),
    'type' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Type'),
      description: new TranslatableMarkup('Ticket type name, e.g. feature or bug.'),
      required: FALSE,
    ),
    'recipe' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Recipe'),
      description: new TranslatableMarkup('Recipe name, e.g. matt.'),
      required: FALSE,
    ),
    'parent' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Parent'),
      description: new TranslatableMarkup('Parent ticket identifier or UUID of the same project, in any state; one that does not resolve is ignored and listed in ignored_references.'),
      required: FALSE,
    ),
    'branch_name' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Branch name'),
      description: new TranslatableMarkup('Git branch for a carrier ticket, e.g. release/1.2; omit to derive it from the identifier and title. Fixed after creation.'),
      required: FALSE,
    ),
    'assignee' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Assignee'),
      description: new TranslatableMarkup('UUID of the user to assign, when they may be assigned in the project’s workspace.'),
      required: FALSE,
    ),
    'reviewers' => new ListInputDefinition(
      label: new TranslatableMarkup('Reviewers'),
      description: new TranslatableMarkup('UUIDs of the users to add as reviewers, each when they may review in the project’s workspace.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Reviewer'),
        description: new TranslatableMarkup('One user UUID.'),
        constraints: ['NotBlank' => []],
      ),
    ),
    'blocked_by' => new ListInputDefinition(
      label: new TranslatableMarkup('Blocked by'),
      description: new TranslatableMarkup('Identifiers or UUIDs of tickets of the same project, in any state, the new ticket waits for; one that does not resolve is ignored and listed in ignored_references.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Ticket'),
        description: new TranslatableMarkup('One ticket identifier or UUID.'),
        constraints: ['NotBlank' => []],
      ),
    ),
    'priority' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Priority'),
      description: new TranslatableMarkup('1 High, 2 Medium or 3 Low; omit for none. Any other value creates nothing.'),
      required: FALSE,
    ),
    'time_estimate' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Time estimate'),
      description: new TranslatableMarkup('Estimated effort in seconds, e.g. 23400 for 6h 30m; 0 or omitted for none. A negative value creates nothing.'),
      required: FALSE,
    ),
    'origin' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Origin'),
      description: new TranslatableMarkup('The source ticket, an absolute http or https URL of at most 2048 characters. Required; it marks the ticket as imported.'),
      constraints: ['NotBlank' => []],
    ),
    'created' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Created'),
      description: new TranslatableMarkup('When the source ticket was created, ISO 8601 with offset, e.g. 2024-03-01T09:30:00+01:00; not in the future.'),
      constraints: ['NotBlank' => []],
    ),
    'changed' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Changed'),
      description: new TranslatableMarkup('When the source ticket last changed, ISO 8601 with offset; not before created, not in the future. Default: created.'),
      required: FALSE,
    ),
    'state' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('State'),
      description: new TranslatableMarkup('Any state id of the workflow, e.g. working or done; default the initial state.'),
      required: FALSE,
    ),
    'author' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Author'),
      description: new TranslatableMarkup('The original author’s e-mail or username. A member of the workspace owns the ticket; otherwise the importer does and this text is kept.'),
      required: FALSE,
    ),
    'number' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Number'),
      description: new TranslatableMarkup('The source ticket number, 1 or more, kept as <project key>-<number>. Taken in the project: nothing is created. Omitted: the next number.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'id' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('UUID'),
      description: new TranslatableMarkup('The new ticket.'),
    ),
    'identifier' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Identifier'),
      description: new TranslatableMarkup('The ticket identifier, e.g. BAKERS-15.'),
      nullable: TRUE,
    ),
    'title' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Title'),
      description: new TranslatableMarkup('The saved ticket title.'),
    ),
    'origin' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Origin'),
      description: new TranslatableMarkup('The stored origin, null when absent or not readable.'),
      nullable: TRUE,
    ),
    'state' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('State'),
      description: new TranslatableMarkup('The stored state id.'),
    ),
    'branch_name' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Branch name'),
      description: new TranslatableMarkup('The ticket’s git branch.'),
      nullable: TRUE,
    ),
    'assignee' => new MapOutputDefinition(
      label: new TranslatableMarkup('Assignee'),
      description: new TranslatableMarkup('The saved account.'),
      nullable: TRUE,
      property_definitions: [
        'uuid' => new OutputDefinition(
          data_type: 'string',
          label: new TranslatableMarkup('UUID'),
          description: new TranslatableMarkup('The user UUID.'),
        ),
        'name' => new OutputDefinition(
          data_type: 'string',
          label: new TranslatableMarkup('Name'),
          description: new TranslatableMarkup('The display name.'),
        ),
        'mail' => new OutputDefinition(
          data_type: 'string',
          label: new TranslatableMarkup('Mail'),
          description: new TranslatableMarkup('The e-mail address, null without mail view access.'),
          nullable: TRUE,
        ),
        'service_account' => new OutputDefinition(
          data_type: 'boolean',
          label: new TranslatableMarkup('Service account'),
          description: new TranslatableMarkup('Whether the account is a workspace service account, not a person.'),
        ),
      ],
    ),
    'reviewers' => new ListOutputDefinition(
      label: new TranslatableMarkup('Reviewers'),
      description: new TranslatableMarkup('The readable reviewers added.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Reviewer'),
        description: new TranslatableMarkup('The saved account.'),
        property_definitions: [
          'uuid' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('UUID'),
            description: new TranslatableMarkup('The user UUID.'),
          ),
          'name' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Name'),
            description: new TranslatableMarkup('The display name.'),
          ),
          'mail' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Mail'),
            description: new TranslatableMarkup('The e-mail address, null without mail view access.'),
            nullable: TRUE,
          ),
          'service_account' => new OutputDefinition(
            data_type: 'boolean',
            label: new TranslatableMarkup('Service account'),
            description: new TranslatableMarkup('Whether the account is a workspace service account, not a person.'),
          ),
        ],
      ),
    ),
    'url' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('URL'),
      description: new TranslatableMarkup('The ticket’s absolute URL, to link it.'),
    ),
    'number' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Number'),
      description: new TranslatableMarkup('The ticket number in the project.'),
      nullable: TRUE,
    ),
    'created' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Created'),
      description: new TranslatableMarkup('The stored creation time, ISO 8601.'),
    ),
    'changed' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Changed'),
      description: new TranslatableMarkup('The stored change time, ISO 8601.'),
    ),
    'ignored_references' => new ListOutputDefinition(
      label: new TranslatableMarkup('Ignored references'),
      description: new TranslatableMarkup('Parent and blocker values that matched no ticket of the project.'),
      item_definition: new OutputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Reference'),
        description: new TranslatableMarkup('The value as given.'),
      ),
    ),
  ],
)]
final class TicketImport extends ToolBase {

  use TicketInputTrait;
  use ProjectInputTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    if (!$this->entities()->getAccessControlHandler('bb_ticket')->createAccess('bb_ticket', $this->currentUser)) {
      throw new \InvalidArgumentException('You may not create tickets.');
    }
    $project = $this->leadProject($values['project']);
    TicketWriteBudget::check($values['description'] ?? '');
    $ignored = [];
    $fields = $this->importFields($project, $values) + $this->createFields($project, $values, $ignored);
    $ticket = $this->entities()->getStorage('bb_ticket')->create($fields);
    assert($ticket instanceof BbTicketInterface);
    if (isset($fields['branch_name']) && !$ticket->get('branch_name')->access('edit', $this->currentUser)) {
      throw new \InvalidArgumentException('You may not set branch_name.');
    }
    $unassigned = !empty($values['assignee']) && !$this->assign($ticket, $values['assignee']);
    $unreviewed = FALSE;
    foreach ($values['reviewers'] ?? [] as $uuid) {
      $unreviewed = !$this->addReviewer($ticket, $uuid) || $unreviewed;
    }
    $this->linkBlockers($project, $ticket, $values['blocked_by'] ?? [], $ignored);
    if (TypeWorkflows::isTerminal($values['workflow'], (string) $ticket->get('state')->value)) {
      // Closed back then, with no worktree here to clean up.
      $ticket->markClosed($fields['changed'])->markCleanedUp();
    }
    $this->assertValid($ticket);
    $ticket->save();
    return $this->imported($ticket, $unassigned, $unreviewed, $ignored);
  }

  /**
   * Appends the project's tickets among the references as blockers, any state.
   *
   * @param \Drupal\bb_core\Entity\BbProjectInterface $project
   *   The project.
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket being imported.
   * @param array<string> $references
   *   Identifiers or UUIDs.
   * @param array<string> $ignored
   *   Collects references that matched no ticket of the project.
   */
  private function linkBlockers(BbProjectInterface $project, BbTicketInterface $ticket, array $references, array &$ignored): void {
    foreach (array_unique($references) as $reference) {
      $blocker = $this->projectTicket($project, $reference, $ignored);
      if ($blocker && !in_array($blocker->id(), $ticket->getBlockedByIds())) {
        $ticket->get('blocked_by')->appendItem($blocker->id());
      }
    }
  }

  /**
   * The fields the create tool sets too, under its rules.
   *
   * @param \Drupal\bb_core\Entity\BbProjectInterface $project
   *   The project.
   * @param array<string, mixed> $values
   *   The tool inputs.
   * @param array<string> $ignored
   *   Collects references that matched no ticket of the project.
   *
   * @return array<string, mixed>
   *   Field values.
   */
  private function createFields(BbProjectInterface $project, array $values, array &$ignored): array {
    $fields = [
      'title' => $values['title'],
      'workflow' => $values['workflow'],
      'project_id' => $project->id(),
      'description' => ['value' => $values['description'] ?? NULL, 'format' => 'bb_rich'],
      'parent_id' => empty($values['parent']) ? NULL : $this->projectTicket($project, $values['parent'], $ignored)?->id(),
      'priority' => $this->priority($values['priority'] ?? NULL, FALSE),
      'time_estimate' => $this->timeEstimate($values['time_estimate'] ?? NULL, FALSE),
    ];
    foreach (array_intersect_key(['type' => 'ticket_type', 'recipe' => 'recipe'], array_filter($values)) as $vid => $field) {
      $fields[$field] = $this->term($project->getGroup()?->getWorkspace(), $vid, $values[$vid])->id();
    }
    if (!empty($values['branch_name'])) {
      $fields['branch_name'] = $values['branch_name'];
    }
    return $fields;
  }

  /**
   * The fields only an import sets: times, origin, state, number, owner, audit.
   *
   * @param \Drupal\bb_core\Entity\BbProjectInterface $project
   *   The project.
   * @param array<string, mixed> $values
   *   The tool inputs.
   *
   * @return array<string, mixed>
   *   Field values.
   *
   * @throws \InvalidArgumentException
   */
  private function importFields(BbProjectInterface $project, array $values): array {
    $now = $this->requestTime();
    $created = $this->pastTime('created', $values['created'], $now);
    $changed = empty($values['changed']) ? $created : $this->pastTime('changed', $values['changed'], $now);
    if ($changed < $created) {
      throw new \InvalidArgumentException('changed must not be before created.');
    }
    $origin = $this->origin($values['origin']);
    if ($origin === NULL) {
      throw new \InvalidArgumentException('origin is required: the absolute http(s) URL of the source ticket.');
    }
    $fields = [
      'origin' => $origin,
      'created' => $created,
      'changed' => $changed,
      'imported_by' => $this->currentUser->id(),
      'imported_at' => $now,
    ];
    if (isset($values['number'])) {
      $fields['number'] = $this->freeNumber($project, (int) $values['number']);
    }
    return $fields + $this->stateField($values['workflow'], $values['state'] ?? NULL) + $this->ownerFields($project, $values['author'] ?? NULL);
  }

  /**
   * The given state as a field value; none keeps the initial state.
   *
   * Given on create, the state is the item's original value: no transition.
   *
   * @return array<string, string>
   *   The state field, or nothing.
   *
   * @throws \InvalidArgumentException
   */
  private function stateField(string $workflow, ?string $state): array {
    if ($state === NULL || $state === '') {
      return [];
    }
    if (TypeWorkflows::stateMetadata($workflow, $state) === []) {
      throw new \InvalidArgumentException(sprintf('state %s is not a state of workflow %s.', $state, $workflow));
    }
    return ['state' => $state];
  }

  /**
   * The owner: a member author, else the importer with the author as text.
   *
   * @return array<string, mixed>
   *   The owner and, for a non-member author, the kept name.
   */
  private function ownerFields(BbProjectInterface $project, ?string $author): array {
    $member = $author ? $this->memberAuthor($project, $author) : NULL;
    if ($member) {
      return ['owner_user_id' => $member->id()];
    }
    return ['owner_user_id' => $this->currentUser->id()] + ($author ? ['imported_author' => mb_substr($author, 0, 255)] : []);
  }

  /**
   * The result for an imported ticket.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The saved ticket.
   * @param bool $unassigned
   *   Whether the assignee was dropped.
   * @param bool $unreviewed
   *   Whether a reviewer was dropped.
   * @param array<string> $ignored
   *   References that matched no ticket of the project.
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  private function imported(BbTicketInterface $ticket, bool $unassigned, bool $unreviewed, array $ignored): ExecutableResult {
    $message = $unassigned
      ? new TranslatableMarkup('Ticket imported without an assignee: no such user can be assigned in this workspace.')
      : new TranslatableMarkup('Ticket imported.');
    if ($unreviewed) {
      $message = new TranslatableMarkup('@imported Not every reviewer was added: no such user can be a reviewer in this workspace.', ['@imported' => $message]);
    }
    $number = $ticket->get('number')->value;
    return ExecutableResult::success($message, [
      'id' => $ticket->uuid(),
      'identifier' => $ticket->getIdentifier() ?: NULL,
      'title' => $ticket->label(),
      'origin' => $this->originOf($ticket),
      'state' => $ticket->get('state')->value,
      'branch_name' => $ticket->get('branch_name')->value,
      ...$this->ticketPeople($ticket),
      'url' => $ticket->toUrl()->setAbsolute()->toString(),
      'number' => $number === NULL ? NULL : (int) $number,
      'created' => $this->isoTime((int) $ticket->get('created')->value),
      'changed' => $this->isoTime((int) $ticket->get('changed')->value),
      'ignored_references' => $ignored,
    ]);
  }

  /**
   * The readable project the caller may create in and leads the workspace of.
   *
   * @throws \InvalidArgumentException
   */
  private function leadProject(string $project): BbProjectInterface {
    $found = $this->readableProject($project);
    if (!$this->fence()->mayCreateIn($this->currentUser, 'bb_ticket', $found)) {
      throw new \InvalidArgumentException(sprintf('You may not create tickets in project %s: you lack the create-ticket right there.', $found->getKey()));
    }
    $workspace = $found->getGroup()?->getWorkspace();
    $account = $this->entities()->getStorage('user')->load($this->currentUser->id());
    $membership = $workspace && $account instanceof UserInterface ? Og::getMembership($workspace, $account) : NULL;
    if (!$membership?->hasRole(WorkspaceProvisioner::WORKSPACE_LEAD_ROLE)) {
      throw new \InvalidArgumentException(sprintf('Only a lead of workspace %s may import tickets.', $workspace?->label() ?? '-'));
    }
    return $found;
  }

  /**
   * A past ISO 8601 date-time with offset as a timestamp.
   *
   * @throws \InvalidArgumentException
   */
  private function pastTime(string $name, string $value, int $now): int {
    // Source systems often export fractional seconds (GitLab, Jira).
    $time = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $value) ?: \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', $value);
    // Overflowing parts such as month 13 parse, with a warning.
    if ($time === FALSE || \DateTimeImmutable::getLastErrors()) {
      throw new \InvalidArgumentException(sprintf('%s must be an ISO 8601 date-time with offset, e.g. 2024-03-01T09:30:00+01:00.', $name));
    }
    if ($time->getTimestamp() > $now) {
      throw new \InvalidArgumentException(sprintf('%s must not be in the future.', $name));
    }
    return $time->getTimestamp();
  }

  /**
   * The number when no ticket of the project holds it.
   *
   * The save claims it again under the row lock; this names the holder first.
   *
   * @throws \InvalidArgumentException
   */
  private function freeNumber(BbProjectInterface $project, int $number): int {
    if ($number < 1) {
      throw new \InvalidArgumentException('number must be 1 or more.');
    }
    $holder = $this->entities()->getStorage('bb_ticket')->loadByProperties([
      'project_id' => $project->id(),
      'number' => $number,
    ]);
    $holder = reset($holder);
    if ($holder instanceof BbTicketInterface) {
      throw new \InvalidArgumentException(sprintf('number %d is taken in project %s by %s; nothing was imported.', $number, $project->getKey(), $holder->getIdentifier()));
    }
    return $number;
  }

  /**
   * The active account of this e-mail or username with an active membership.
   */
  private function memberAuthor(BbProjectInterface $project, string $author): ?UserInterface {
    $workspace = $project->getGroup()?->getWorkspace();
    $storage = $this->entities()->getStorage('user');
    $field = str_contains($author, '@') ? 'mail' : 'name';
    $accounts = $storage->loadByProperties([$field => $author, 'status' => 1]);
    $account = reset($accounts);
    return $workspace && $account instanceof UserInterface && Og::getMembership($workspace, $account) ? $account : NULL;
  }

  /**
   * The readable ticket of this project, any state; else listed as ignored.
   *
   * @param \Drupal\bb_core\Entity\BbProjectInterface $project
   *   The project.
   * @param string $reference
   *   Identifier or UUID.
   * @param array<string> $ignored
   *   Collects references that matched no ticket of the project.
   */
  private function projectTicket(BbProjectInterface $project, string $reference, array &$ignored): ?BbTicketInterface {
    try {
      $ticket = $this->readableTicket($reference);
    }
    catch (\InvalidArgumentException) {
      $ticket = NULL;
    }
    if ($ticket && (int) $ticket->get('project_id')->target_id === (int) $project->id()) {
      return $ticket;
    }
    $ignored[] = $reference;
    return NULL;
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // Access depends on the values; doExecute() checks it.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
