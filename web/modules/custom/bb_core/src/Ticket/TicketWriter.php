<?php

declare(strict_types=1);

namespace Drupal\bb_core\Ticket;

use Drupal\bb_core\Access\BbRankEntityFence;
use Drupal\bb_core\Access\ClosedTicketFields;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Run\ActiveRuns;
use Drupal\bb_core\TicketWriteBudget;
use Drupal\bb_core\Workflow\TypeWorkflows;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountSwitcherInterface;

/**
 * Creates, imports and updates tickets from user input, as the given user.
 *
 * A write is saved whole or not at all: a refused input leaves no ticket, no
 * change and no term created on the way.
 *
 * Every rule of a ticket write meets here, hence its many collaborators.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final class TicketWriter {

  /**
   * Finds what the input names.
   */
  private readonly TicketReferences $references;

  /**
   * Applies the input to the fields.
   */
  private readonly TicketChanges $changes;

  /**
   * Checks an import and gives the fields only an import sets.
   */
  private readonly TicketImportFields $importFields;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    EntityFieldManagerInterface $entityFieldManager,
    private readonly Connection $database,
    private readonly AccountSwitcherInterface $accountSwitcher,
    BbRankEntityFence $fence,
    private readonly MemoryCacheInterface $memoryCache,
    private readonly ActiveRuns $activeRuns,
    TimeInterface $time,
  ) {
    $this->references = new TicketReferences($entityTypeManager, $fence);
    $this->changes = new TicketChanges($this->references, $entityFieldManager);
    $this->importFields = new TicketImportFields($entityTypeManager, $this->references, $time);
  }

  /**
   * Changes a ticket.
   *
   * @param string $ticketRef
   *   Identifier or UUID.
   * @param array<string, mixed> $changes
   *   The inputs of the ticket_update tool; NULL means not given. An empty
   *   string or 0 clears a value that may be empty.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   Whose rights decide, whoever is logged in.
   *
   * @return \Drupal\bb_core\Entity\BbTicketInterface
   *   The ticket as stored.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  public function update(string $ticketRef, array $changes, AccountInterface $as): BbTicketInterface {
    $ticket = $this->write($as, function () use ($ticketRef, $changes, $as): BbTicketInterface {
      $given = array_filter(array_intersect_key($changes, TicketChanges::FIELDS), static fn ($value): bool => $value !== NULL);
      if (!$given) {
        throw new TicketInputException('Give a title, a description, a conductor, an assignee, labels to add or remove, frozen, a priority, a time estimate, an origin, environments or referenced tickets to add or remove, blockers to add or remove, a base branch, a parent or a milestone.');
      }
      $this->assertDisjointLists($given);
      $this->assertChangeableWhenClosed($this->references->ticket($ticketRef, $as), $ticketRef, $given);
      $ticket = $this->references->ticket($ticketRef, $as, array_values(array_intersect_key(TicketChanges::FIELDS, $given)));
      if (array_intersect($this->references->projectIds('bb_environment', $ticket, $given['environments_add'] ?? []), $this->references->projectIds('bb_environment', $ticket, $given['environments_remove'] ?? []))) {
        throw new TicketInputException('An environment is both added and removed.');
      }
      $this->assertBranchMovable($ticket, $given);
      TicketWriteBudget::check($given['description'] ?? '');
      foreach ($given as $input => $value) {
        $this->changes->change($ticket, $input, $value, $as);
      }
      return $ticket;
    });
    $saved = $this->entityTypeManager->getStorage('bb_ticket')->loadUnchanged($ticket->id());
    assert($saved instanceof BbTicketInterface);
    return $saved;
  }

  /**
   * Creates a ticket.
   *
   * An assignee or reviewer the workspace does not accept is left out; the
   * returned ticket shows who was saved.
   *
   * @param array<string, mixed> $values
   *   The inputs of the ticket_create tool.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   Whose rights decide, whoever is logged in.
   *
   * @return \Drupal\bb_core\Entity\BbTicketInterface
   *   The saved ticket.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  public function create(array $values, AccountInterface $as): BbTicketInterface {
    return $this->write($as, fn (): BbTicketInterface => $this->newTicket($values, [], $as));
  }

  /**
   * Imports a ticket with its original times, state, number and author.
   *
   * Only a lead of the project's workspace may. People are left out as in
   * create(); a parent or blocker that does not resolve is ignored and named.
   *
   * @param array<string, mixed> $values
   *   The inputs of the ticket_import tool.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   Whose rights decide, whoever is logged in.
   *
   * @return array{ticket: \Drupal\bb_core\Entity\BbTicketInterface, ignored_references: list<string>}
   *   The saved ticket and the ignored references as given.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  public function import(array $values, AccountInterface $as): array {
    $ignored = [];
    $ticket = $this->write($as, function () use ($values, $as, &$ignored): BbTicketInterface {
      [$fields, $ignored] = $this->importFields->resolve($this->references->project($values['project'], $as), $values, $as);
      $ticket = $this->newTicket(['parent' => NULL, 'blocked_by' => [], 'base_branch' => NULL] + $values, $fields, $as);
      if (TypeWorkflows::isTerminal($ticket->getWorkflow(), (string) $ticket->get('state')->value)) {
        // Closed back then, with no worktree here to clean up.
        $ticket->markClosed((int) $ticket->get('changed')->value)->markCleanedUp();
      }
      return $ticket;
    });
    return ['ticket' => $ticket, 'ignored_references' => $ignored];
  }

  /**
   * The readable ticket, with fields given only when all are editable.
   *
   * @param string $ref
   *   Identifier or UUID.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   Whose rights decide, whoever is logged in.
   * @param array<string> $fields
   *   Fields the caller writes; none asks for read access only.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  public function ticket(string $ref, AccountInterface $as, array $fields = []): BbTicketInterface {
    return $this->runAs($as, fn (): BbTicketInterface => $this->references->ticket($ref, $as, $fields));
  }

  /**
   * The term of this vocabulary and name in the workspace, created if missing.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  public function term(?BbWorkspaceInterface $workspace, string $vid, string $name, AccountInterface $as): ContentEntityInterface {
    return $this->runAs($as, fn (): ContentEntityInterface => $this->references->term($workspace, $vid, $name, $as));
  }

  /**
   * Fails on the first violation of an entity about to be saved.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  public static function assertValid(ContentEntityInterface $entity): void {
    $violations = $entity->validate();
    if ($violations->count() > 0) {
      $violation = $violations->get(0);
      throw new TicketInputException(sprintf('%s: %s', $violation->getPropertyPath(), strip_tags((string) $violation->getMessage())));
    }
  }

  /**
   * Runs the work as this user; scoped queries follow the current user only.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user.
   * @param callable(): T $work
   *   The work.
   *
   * @return T
   *   What the work returns.
   *
   * @template T
   */
  private function runAs(AccountInterface $account, callable $work): mixed {
    $this->accountSwitcher->switchTo($account);
    try {
      return $work();
    }
    finally {
      $this->accountSwitcher->switchBack();
    }
  }

  /**
   * Validates and saves the prepared ticket, or leaves nothing behind.
   *
   * @param \Drupal\Core\Session\AccountInterface $as
   *   Whose rights decide.
   * @param callable(): \Drupal\bb_core\Entity\BbTicketInterface $prepare
   *   Returns the ticket to save.
   *
   * @return \Drupal\bb_core\Entity\BbTicketInterface
   *   The saved ticket.
   */
  private function write(AccountInterface $as, callable $prepare): BbTicketInterface {
    return $this->runAs($as, function () use ($prepare): BbTicketInterface {
      $transaction = $this->database->startTransaction();
      try {
        $ticket = $prepare();
        self::assertValid($ticket);
        $ticket->save();
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        // Loaded objects still carry the refused values. Not resetCache():
        // that clears the cache_entity bin all requests share.
        $this->memoryCache->deleteAll();
        throw $e;
      }
      // Leaving the scope commits.
      return $ticket;
    });
  }

  /**
   * A new, unsaved ticket.
   *
   * @param array<string, mixed> $values
   *   The create inputs.
   * @param array<string, mixed> $import
   *   Checked field values of an import, which win over the inputs.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   Whose rights decide.
   *
   * @return \Drupal\bb_core\Entity\BbTicketInterface
   *   The ticket.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  private function newTicket(array $values, array $import, AccountInterface $as): BbTicketInterface {
    if (!$this->entityTypeManager->getAccessControlHandler('bb_ticket')->createAccess('bb_ticket', $as)) {
      throw new TicketInputException('You may not create tickets.');
    }
    $project = $this->references->creatableProject($values['project'], $as);
    TicketWriteBudget::check($values['description'] ?? '');
    $ticket = $this->entityTypeManager->getStorage('bb_ticket')->create($import + $this->newFields($project, $values, $as));
    assert($ticket instanceof BbTicketInterface);
    if (!empty($values['branch_name']) && !$ticket->get('branch_name')->access('edit', $as)) {
      throw new TicketInputException('You may not set branch_name.');
    }
    if (!empty($values['assignee'])) {
      $this->changes->assign($ticket, $values['assignee']);
    }
    foreach ($values['reviewers'] ?? [] as $uuid) {
      $this->changes->addReviewer($ticket, $uuid);
    }
    $this->changes->addBlockers($ticket, $values['blocked_by'] ?? [], $as);
    return $ticket;
  }

  /**
   * The fields of a new ticket.
   *
   * @param \Drupal\bb_core\Entity\BbProjectInterface $project
   *   The ticket's project.
   * @param array<string, mixed> $values
   *   The create inputs.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   Whose rights decide.
   *
   * @return array<string, mixed>
   *   Field values.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  private function newFields(BbProjectInterface $project, array $values, AccountInterface $as): array {
    $fields = [
      'title' => $values['title'],
      'workflow' => $values['workflow'],
      'project_id' => $project->id(),
      'description' => ['value' => $values['description'] ?? NULL, 'format' => 'bb_rich'],
      'parent_id' => empty($values['parent']) ? NULL : $this->references->ticket($values['parent'], $as)->id(),
      'priority' => isset($values['priority']) ? $this->changes->priority((int) $values['priority'], FALSE) : NULL,
      'time_estimate' => $this->changes->timeEstimate((int) ($values['time_estimate'] ?? 0), FALSE),
      'origin' => OriginUrl::clean($values['origin'] ?? '') ?: NULL,
      'base_branch_override' => ($values['base_branch'] ?? '') === '' ? NULL : $values['base_branch'],
    ];
    foreach (array_intersect_key(['type' => 'ticket_type', 'recipe' => 'recipe'], array_filter($values)) as $vid => $field) {
      $fields[$field] = $this->references->term($project->getGroup()?->getWorkspace(), $vid, $values[$vid], $as)->id();
    }
    if (!empty($values['branch_name'])) {
      $fields['branch_name'] = $values['branch_name'];
    }
    return $fields;
  }

  /**
   * Refuses a closed ticket any input but the ones that stay editable.
   *
   * Says why before the access check.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param string $ref
   *   The ticket as the caller named it.
   * @param array<string, mixed> $given
   *   The given update inputs.
   */
  private function assertChangeableWhenClosed(BbTicketInterface $ticket, string $ref, array $given): void {
    foreach (array_intersect_key(TicketChanges::FIELDS, $given) as $field) {
      if ($ticket->isClosed() && !ClosedTicketFields::isEditable($field, TRUE)) {
        throw new TicketInputException(sprintf('Ticket %s is closed and can no longer be changed.', $ref));
      }
    }
  }

  /**
   * Refuses to move the base branch while work depends on it.
   *
   * An active run's worktree and a reviewed MR are cut from the current base.
   * shortcut: only this writer is guarded, not the ticket form's parent
   * widget; guard the field itself once the form must enforce it too.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The open ticket being changed.
   * @param array<string, mixed> $given
   *   The given update inputs.
   */
  private function assertBranchMovable(BbTicketInterface $ticket, array $given): void {
    $reason = match (TRUE) {
      !isset($given['base_branch']) && !isset($given['parent']) => NULL,
      $ticket->get('state')->value === 'review' => 'is in review',
      $this->activeRuns->has($ticket) => 'has an active run',
      default => NULL,
    };
    if ($reason !== NULL) {
      throw new TicketInputException(sprintf('Ticket %s %s; its base branch and parent cannot change now.', $ticket->getIdentifier(), $reason));
    }
  }

  /**
   * Refuses contradictory operations before changing any field.
   *
   * @param array<string, mixed> $given
   *   The given update inputs.
   */
  private function assertDisjointLists(array $given): void {
    $both = array_intersect($given['labels_add'] ?? [], $given['labels_remove'] ?? []);
    if ($both) {
      throw new TicketInputException(sprintf('Label %s is both added and removed.', reset($both)));
    }
    if (array_intersect($given['reviewers_add'] ?? [], $given['reviewers_remove'] ?? [])) {
      throw new TicketInputException('A reviewer is both added and removed.');
    }
    if (array_intersect(array_column($given['links_add'] ?? [], 'uri'), $given['links_remove'] ?? [])) {
      throw new TicketInputException('A link URI is both added and removed.');
    }
    // Compare tickets, not strings: an identifier and a UUID may name one.
    foreach (['blocked_by' => 'A blocker', 'referenced_tickets' => 'A referenced ticket'] as $field => $name) {
      if (array_intersect($this->references->ticketIds($given[$field . '_add'] ?? []), $this->references->ticketIds($given[$field . '_remove'] ?? []))) {
        throw new TicketInputException($name . ' is both added and removed.');
      }
    }
  }

}
