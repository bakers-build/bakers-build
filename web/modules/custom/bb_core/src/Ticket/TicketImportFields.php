<?php

declare(strict_types=1);

namespace Drupal\bb_core\Ticket;

use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Workflow\TypeWorkflows;
use Drupal\bb_core\Workspace\WorkspaceProvisioner;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\og\Og;
use Drupal\user\UserInterface;

/**
 * Checks an import and turns its input into the fields only an import sets.
 *
 * Internal to TicketWriter, which makes the acting user the current one first.
 */
final class TicketImportFields {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TicketReferences $references,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Times, origin, state, number, owner, audit and relations of an import.
   *
   * @param \Drupal\bb_core\Entity\BbProjectInterface $project
   *   The project.
   * @param array<string, mixed> $values
   *   The inputs of the ticket_import tool.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   The importer, who must lead the project's workspace.
   *
   * @return array{array<string, mixed>, list<string>}
   *   Field values, and the references that matched no ticket of the project.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  public function resolve(BbProjectInterface $project, array $values, AccountInterface $as): array {
    $this->assertLead($project, $as);
    $now = $this->time->getRequestTime();
    $created = $this->pastTime('created', $values['created'] ?? '', $now);
    $changed = empty($values['changed']) ? $created : $this->pastTime('changed', $values['changed'], $now);
    if ($changed < $created) {
      throw new TicketInputException('changed must not be before created.');
    }
    if (OriginUrl::clean($values['origin'] ?? '') === '') {
      throw new TicketInputException('origin is required: the absolute http(s) URL of the source ticket.');
    }
    $fields = [
      'created' => $created,
      'changed' => $changed,
      'imported_by' => $as->id(),
      'imported_at' => $now,
    ];
    if (isset($values['number'])) {
      $fields['number'] = $this->freeNumber($project, (int) $values['number']);
    }
    $fields += $this->stateField($values['workflow'], $values['state'] ?? NULL) + $this->ownerFields($project, $values['author'] ?? NULL, $as);
    $ignored = [];
    $fields['parent_id'] = $this->projectTickets($project, array_filter([$values['parent'] ?? NULL]), $as, $ignored)[0] ?? NULL;
    $fields['blocked_by'] = $this->projectTickets($project, array_unique($values['blocked_by'] ?? []), $as, $ignored);
    return [$fields, $ignored];
  }

  /**
   * Refuses everyone but a lead of the project's workspace.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  private function assertLead(BbProjectInterface $project, AccountInterface $as): void {
    $workspace = $project->getGroup()?->getWorkspace();
    $account = $this->entityTypeManager->getStorage('user')->load($as->id());
    $membership = $workspace && $account instanceof UserInterface ? Og::getMembership($workspace, $account) : NULL;
    if (!$membership?->hasRole(WorkspaceProvisioner::WORKSPACE_LEAD_ROLE)) {
      throw new TicketInputException(sprintf('Only a lead of workspace %s may import tickets.', $workspace?->label() ?? '-'));
    }
  }

  /**
   * A past ISO 8601 date-time with offset as a timestamp.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  private function pastTime(string $name, string $value, int $now): int {
    // Source systems often export fractional seconds (GitLab, Jira).
    $time = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $value) ?: \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', $value);
    // Overflowing parts such as month 13 parse, with a warning.
    if ($time === FALSE || \DateTimeImmutable::getLastErrors()) {
      throw new TicketInputException(sprintf('%s must be an ISO 8601 date-time with offset, e.g. 2024-03-01T09:30:00+01:00.', $name));
    }
    if ($time->getTimestamp() > $now) {
      throw new TicketInputException(sprintf('%s must not be in the future.', $name));
    }
    return $time->getTimestamp();
  }

  /**
   * The number when no ticket of the project holds it.
   *
   * The save claims it again under the row lock; this names the holder first.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  private function freeNumber(BbProjectInterface $project, int $number): int {
    if ($number < 1) {
      throw new TicketInputException('number must be 1 or more.');
    }
    $holder = $this->entityTypeManager->getStorage('bb_ticket')->loadByProperties([
      'project_id' => $project->id(),
      'number' => $number,
    ]);
    $holder = reset($holder);
    if ($holder instanceof BbTicketInterface) {
      throw new TicketInputException(sprintf('number %d is taken in project %s by %s; nothing was imported.', $number, $project->getKey(), $holder->getIdentifier()));
    }
    return $number;
  }

  /**
   * The given state as a field value; none keeps the initial state.
   *
   * Given on create, the state is the item's original value: no transition.
   *
   * @return array<string, string>
   *   The state field, or nothing.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  private function stateField(string $workflow, ?string $state): array {
    if ($state === NULL || $state === '') {
      return [];
    }
    if (TypeWorkflows::stateMetadata($workflow, $state) === []) {
      throw new TicketInputException(sprintf('state %s is not a state of workflow %s.', $state, $workflow));
    }
    return ['state' => $state];
  }

  /**
   * The owner: a member author, else the importer with the author as text.
   *
   * @return array<string, mixed>
   *   The owner and, for a non-member author, the kept name.
   */
  private function ownerFields(BbProjectInterface $project, ?string $author, AccountInterface $as): array {
    $member = $author ? $this->memberAuthor($project, $author) : NULL;
    if ($member) {
      return ['owner_user_id' => $member->id()];
    }
    return ['owner_user_id' => $as->id()] + ($author ? ['imported_author' => mb_substr($author, 0, 255)] : []);
  }

  /**
   * The active account of this e-mail or username with an active membership.
   */
  private function memberAuthor(BbProjectInterface $project, string $author): ?UserInterface {
    $workspace = $project->getGroup()?->getWorkspace();
    $field = str_contains($author, '@') ? 'mail' : 'name';
    $accounts = $this->entityTypeManager->getStorage('user')->loadByProperties([$field => $author, 'status' => 1]);
    $account = reset($accounts);
    return $workspace && $account instanceof UserInterface && Og::getMembership($workspace, $account) ? $account : NULL;
  }

  /**
   * The ids of the readable tickets of this project, in any state.
   *
   * @param \Drupal\bb_core\Entity\BbProjectInterface $project
   *   The project.
   * @param array<string> $references
   *   Identifiers or UUIDs.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   Whose rights decide.
   * @param list<string> $ignored
   *   Collects references that matched no ticket of the project.
   *
   * @return list<int|string|null>
   *   Ticket ids, each once.
   */
  private function projectTickets(BbProjectInterface $project, array $references, AccountInterface $as, array &$ignored): array {
    $ids = [];
    foreach ($references as $reference) {
      try {
        $ticket = $this->references->ticket($reference, $as);
      }
      catch (TicketInputException) {
        $ticket = NULL;
      }
      if ($ticket && (int) $ticket->get('project_id')->target_id === (int) $project->id()) {
        $ids[] = $ticket->id();
        continue;
      }
      $ignored[] = $reference;
    }
    return array_values(array_unique($ids));
  }

}
