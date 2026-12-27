<?php

declare(strict_types=1);

namespace Drupal\bb_core\Ticket;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\user\UserInterface;

/**
 * Applies checked input to a ticket's fields without saving it.
 *
 * Internal to TicketWriter, which validates and saves the ticket.
 */
final class TicketChanges {

  /**
   * Ticket fields keyed by the update input that writes them.
   */
  public const FIELDS = [
    'title' => 'title',
    'description' => 'description',
    'conductor' => 'conductor_id',
    'assignee' => 'assignee_user_id',
    'labels_add' => 'labels',
    'labels_remove' => 'labels',
    'frozen' => 'frozen',
    'priority' => 'priority',
    'time_estimate' => 'time_estimate',
    'origin' => 'origin',
    'environments_add' => 'environments',
    'environments_remove' => 'environments',
    'referenced_tickets_add' => 'referenced_tickets',
    'referenced_tickets_remove' => 'referenced_tickets',
    'reviewers_add' => 'reviewers',
    'reviewers_remove' => 'reviewers',
    'links_add' => 'links',
    'links_remove' => 'links',
    'blocked_by_add' => 'blocked_by',
    'blocked_by_remove' => 'blocked_by',
    'base_branch' => 'base_branch_override',
    'parent' => 'parent_id',
    'milestone' => 'milestone_id',
  ];

  public function __construct(
    private readonly TicketReferences $references,
    private readonly EntityFieldManagerInterface $entityFieldManager,
  ) {}

  /**
   * Applies one update input to the ticket.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  public function change(BbTicketInterface $ticket, string $input, mixed $value, AccountInterface $as): void {
    $workspace = $ticket->getProject()?->getGroup()?->getWorkspace();
    match ($input) {
      'assignee' => $this->setAssignee($ticket, $value),
      'links_add' => $this->addLinks($ticket, $value),
      'links_remove' => $ticket->get('links')->filter(static fn ($item): bool => !in_array($item->uri, $value, TRUE)),
      'reviewers_add' => $this->addReviewers($ticket, $value),
      'reviewers_remove' => $this->removeReviewers($ticket, $value),
      'labels_add' => $this->append($ticket, 'labels', array_map(fn (string $name) => $this->references->term($workspace, 'label', $name, $as)->id(), array_unique($value))),
      'labels_remove' => $this->drop($ticket, 'labels', $this->references->termIds($workspace, 'label', 'name', $value)),
      'environments_add' => $this->append($ticket, 'environments', array_map(fn (string $name): string => $this->references
        ->projectIds('bb_environment', $ticket, [$name])[0]
        ?? throw new TicketInputException(sprintf('Environment %s is not one of the project’s environments.', $name)), array_unique($value))),
      'environments_remove' => $this->drop($ticket, 'environments', $this->references->projectIds('bb_environment', $ticket, $value)),
      'referenced_tickets_add' => $this->append($ticket, 'referenced_tickets', array_map(fn (string $ref) => $this->references->ticket($ref, $as)->id(), array_unique($value))),
      'referenced_tickets_remove' => $this->drop($ticket, 'referenced_tickets', $this->references->ticketIds($value)),
      'blocked_by_add' => $this->addBlockers($ticket, $value, $as),
      'blocked_by_remove' => $this->drop($ticket, 'blocked_by', $this->references->ticketIds($value)),
      'milestone' => $ticket->set('milestone_id', $value === '' ? NULL : $this->references
        ->projectIds('bb_milestone', $ticket, [$value])[0]
        ?? throw new TicketInputException(sprintf('Milestone %s is not one of the project’s milestones.', $value))),
      default => $ticket->set(self::FIELDS[$input], $this->single($input, $value, $as)),
    };
  }

  /**
   * The value to store for an update input that replaces its field.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  private function single(string $input, mixed $value, AccountInterface $as): mixed {
    return match ($input) {
      'description' => ['value' => $value, 'format' => 'bb_rich'],
      'conductor' => $this->references->conductorId($value),
      'frozen' => (bool) $value,
      'priority' => $this->priority((int) $value, TRUE),
      'time_estimate' => $this->timeEstimate((int) $value, TRUE),
      'origin' => OriginUrl::clean($value) ?: NULL,
      'base_branch' => $value === '' ? NULL : $value,
      'parent' => $value === '' ? NULL : $this->references->ticket($value, $as)->id(),
      default => $value,
    };
  }

  /**
   * Appends the references the field lacks, keeping the rest.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket being changed.
   * @param string $field
   *   A reference field.
   * @param array<int|string|null> $ids
   *   Target ids.
   */
  private function append(BbTicketInterface $ticket, string $field, array $ids): void {
    $present = array_column($ticket->get($field)->getValue(), 'target_id');
    foreach ($ids as $id) {
      if (!in_array($id, $present)) {
        $ticket->get($field)->appendItem($id);
        $present[] = $id;
      }
    }
  }

  /**
   * Drops these references, keeping every other one in its order.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket being changed.
   * @param string $field
   *   A reference field.
   * @param array<int|string|null> $ids
   *   Target ids.
   */
  private function drop(BbTicketInterface $ticket, string $field, array $ids): void {
    $ticket->get($field)->filter(static fn ($item): bool => !in_array($item->target_id, $ids));
  }

  /**
   * Appends readable, open blockers the ticket lacks, keeping the rest.
   *
   * Project and cycle rules stay with the field's constraints; the open rule
   * mirrors the form's picker, which offers open tickets only.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket being changed or created.
   * @param array<string> $refs
   *   Ticket identifiers or UUIDs.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   Whose rights decide.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  public function addBlockers(BbTicketInterface $ticket, array $refs, AccountInterface $as): void {
    foreach (array_unique($refs) as $ref) {
      $blocker = $this->references->ticket($ref, $as);
      if ($blocker->isClosed() && !in_array($blocker->id(), $ticket->getBlockedByIds())) {
        throw new TicketInputException(sprintf("blocked_by: %s is closed. Choose open blocking tickets from this ticket's project.", $ref));
      }
      $this->append($ticket, 'blocked_by', [$blocker->id()]);
    }
  }

  /**
   * Assigns an eligible user by UUID, or clears the assignee on empty.
   *
   * The conductor is left alone; BbTicket::preSave() refills an empty
   * assignee from it.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  private function setAssignee(BbTicketInterface $ticket, string $uuid): void {
    if ($uuid === '') {
      $ticket->set('assignee_user_id', NULL);
    }
    elseif (!$this->assign($ticket, $uuid)) {
      throw new TicketInputException('No such user can be assigned in this workspace.');
    }
  }

  /**
   * Assigns the active account of this UUID when the field's rule allows.
   *
   * The assignee field's own validation (ValidReference with its selection
   * handler) decides, as in the web form. Returns whether it was assigned.
   */
  public function assign(BbTicketInterface $ticket, string $uuid): bool {
    $account = $this->references->activeAccount($uuid);
    if (!$account) {
      return FALSE;
    }
    $ticket->set('assignee_user_id', $account->id());
    if ($ticket->get('assignee_user_id')->validate()->count() === 0) {
      return TRUE;
    }
    $ticket->set('assignee_user_id', NULL);
    return FALSE;
  }

  /**
   * Adds the active account of this UUID as a reviewer when allowed.
   *
   * The reviewers field's own validation decides, as for the assignee.
   * Returns the account, NULL when it was not added.
   */
  public function addReviewer(BbTicketInterface $ticket, string $uuid): ?UserInterface {
    $account = $this->references->activeAccount($uuid);
    if (!$account) {
      return NULL;
    }
    $reviewers = $ticket->get('reviewers')->getValue();
    $this->append($ticket, 'reviewers', [$account->id()]);
    if ($ticket->get('reviewers')->validate()->count() === 0) {
      return $account;
    }
    $ticket->set('reviewers', $reviewers);
    return NULL;
  }

  /**
   * Adds reviewers, refusing one who cannot review in this workspace.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket being changed.
   * @param array<string> $uuids
   *   Reviewer user UUIDs.
   *
   * @return array<int|string|null>
   *   The reviewers' account ids.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  private function addReviewers(BbTicketInterface $ticket, array $uuids): array {
    $ids = [];
    foreach (array_unique($uuids) as $uuid) {
      $account = $this->addReviewer($ticket, $uuid)
        ?? throw new TicketInputException('No such user can be a reviewer in this workspace.');
      $ids[] = $account->id();
    }
    return $ids;
  }

  /**
   * Removes eligible users by UUID, keeping every other reviewer.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket being changed.
   * @param array<string> $uuids
   *   Reviewer user UUIDs.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  private function removeReviewers(BbTicketInterface $ticket, array $uuids): void {
    // Adding first applies the same eligibility check.
    $this->drop($ticket, 'reviewers', $this->addReviewers($ticket, $uuids));
  }

  /**
   * Upserts exact URIs in place; missing title preserves the stored title.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket being changed.
   * @param array<array{uri: string, title?: string|null}> $links
   *   Links to add or retitle.
   */
  private function addLinks(BbTicketInterface $ticket, array $links): void {
    $stored = $ticket->get('links')->getValue();
    foreach ($links as $link) {
      $index = array_search($link['uri'], array_column($stored, 'uri'), TRUE);
      if ($index === FALSE) {
        $stored[] = ['uri' => $link['uri'], 'title' => $link['title'] ?? ''];
      }
      elseif (isset($link['title'])) {
        $stored[$index]['title'] = $link['title'];
      }
    }
    $ticket->set('links', $stored);
  }

  /**
   * A priority checked against the field's allowed values.
   *
   * The field's own violation names no values, so the error lists them.
   *
   * @param int $value
   *   The given priority.
   * @param bool $clearable
   *   Whether 0 clears the priority, as on update.
   *
   * @return int|null
   *   The priority to store, NULL for a cleared one.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  public function priority(int $value, bool $clearable): ?int {
    if ($clearable && $value === 0) {
      return NULL;
    }
    $allowed = $this->entityFieldManager->getFieldStorageDefinitions('bb_ticket')['priority']->getSetting('allowed_values');
    if (isset($allowed[$value])) {
      return $value;
    }
    $labels = array_map(static fn ($key, $label): string => sprintf('%d (%s)', $key, $label), array_keys($allowed), $allowed);
    $last = array_pop($labels);
    throw new TicketInputException(sprintf('Priority must be %s or %s%s.', implode(', ', $labels), $last, $clearable ? '; 0 clears it' : ''));
  }

  /**
   * A time estimate in seconds; 0 means none.
   *
   * @param int $value
   *   The given seconds.
   * @param bool $clearable
   *   Whether the message names 0 as clearing, as on update.
   *
   * @return int|null
   *   The seconds to store, NULL for none.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  public function timeEstimate(int $value, bool $clearable): ?int {
    // The upper bound is the integer column's.
    if ($value < 0 || $value > 2147483647) {
      throw new TicketInputException('Time estimate must be whole seconds from 0 to 2147483647' . ($clearable ? '; 0 clears it.' : '.'));
    }
    return $value ?: NULL;
  }

}
