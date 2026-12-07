<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\bb_core\Access\BbRankEntityFence;
use Drupal\bb_core\Entity\BbTerm;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Ticket\OriginUrl;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\user\UserInterface;

/**
 * Resolves a tool's `ticket` input, an identifier or UUID, under view access.
 */
trait TicketInputTrait {

  /**
   * The entity type manager; ToolBase's final constructor injects no more.
   */
  protected function entities(): EntityTypeManagerInterface {
    return \Drupal::entityTypeManager();
  }

  /**
   * The request time; ToolBase's final constructor injects no time service.
   */
  protected function requestTime(): int {
    return \Drupal::time()->getRequestTime();
  }

  /**
   * A timestamp as the tools return it: ISO 8601, machine-readable.
   */
  protected function isoTime(int $timestamp): string {
    return date('c', $timestamp);
  }

  /**
   * The fence that decides where the caller may create.
   */
  protected function fence(): BbRankEntityFence {
    return \Drupal::service('bb_core.rank_entity_fence');
  }

  /**
   * The readable ticket, or an input error naming the value.
   *
   * @throws \InvalidArgumentException
   */
  protected function readableTicket(string $ticket): BbTicketInterface {
    $field = Uuid::isValid($ticket) ? 'uuid' : 'identifier';
    $storage = $this->entities()->getStorage('bb_ticket');
    // The scoped query is the read boundary JSON:API collections use too.
    $ids = $storage->getQuery()->accessCheck(TRUE)->condition($field, $ticket)->range(0, 1)->execute();
    $entity = $ids ? $storage->load(reset($ids)) : NULL;
    if (!$entity instanceof BbTicketInterface || !$entity->access('view', $this->currentUser)) {
      throw new \InvalidArgumentException(sprintf('Ticket %s does not exist or is not readable.', $ticket));
    }
    return $entity;
  }

  /**
   * Appends readable, open blockers the ticket lacks, keeping the rest.
   *
   * Project and cycle rules stay with the field's constraints; the open rule
   * mirrors the form's picker, which offers open tickets only.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket being changed or created.
   * @param array<string> $values
   *   Ticket identifiers or UUIDs.
   *
   * @throws \InvalidArgumentException
   */
  protected function addBlockers(BbTicketInterface $ticket, array $values): void {
    $present = array_map('strval', $ticket->getBlockedByIds());
    foreach (array_unique($values) as $value) {
      $blocker = $this->readableTicket($value);
      if (in_array((string) $blocker->id(), $present, TRUE)) {
        continue;
      }
      if ($blocker->isClosed()) {
        throw new \InvalidArgumentException(sprintf("blocked_by: %s is closed. Choose open blocking tickets from this ticket's project.", $value));
      }
      $ticket->get('blocked_by')->appendItem($blocker->id());
      $present[] = (string) $blocker->id();
    }
  }

  /**
   * The readable blockers as the read and update tools return them.
   *
   * @return array<array{identifier: string, title: string, state: string}>
   *   Each blocker's identifier, title and state, in stored order.
   */
  protected function blockers(BbTicketInterface $ticket): array {
    if (!$ticket->get('blocked_by')->access('view', $this->currentUser)) {
      return [];
    }
    return $this->ticketRows($ticket->getBlockedByIds());
  }

  /**
   * The base_branch_override to store for a base_branch input.
   *
   * @return string|null
   *   The branch, NULL for an empty or absent one; the field checks the name.
   */
  protected function baseBranchOverride(?string $value): ?string {
    return $value === '' ? NULL : $value;
  }

  /**
   * The readable parent as the ticket tools return it.
   *
   * @return array{identifier: string, title: string, state: string}|null
   *   The parent's identifier, title and state; NULL when unset or unreadable.
   */
  protected function parentRow(BbTicketInterface $ticket): ?array {
    $id = $ticket->get('parent_id')->target_id;
    return $id === NULL ? NULL : ($this->ticketRows([$id])[0] ?? NULL);
  }

  /**
   * The readable tickets of these ids, as identifier, title and state rows.
   *
   * @param array<int|string> $ids
   *   Ticket ids, in the order to return.
   *
   * @return array<array{identifier: string, title: string, state: string}>
   *   One row per readable ticket; unreadable ones are omitted.
   */
  protected function ticketRows(array $ids): array {
    if (!$ids) {
      return [];
    }
    $storage = $this->entities()->getStorage('bb_ticket');
    // Entity access alone admits other workspaces; the scoped query does not.
    $readable = array_map('intval', $storage->getQuery()->accessCheck(TRUE)->condition('id', $ids, 'IN')->execute());
    $rows = [];
    foreach ($storage->loadMultiple(array_intersect($ids, $readable)) as $found) {
      if ($found instanceof BbTicketInterface && $found->access('view', $this->currentUser)) {
        $rows[] = [
          'identifier' => $found->getIdentifier(),
          'title' => $found->getTitle(),
          'state' => (string) $found->get('state')->value,
        ];
      }
    }
    return $rows;
  }

  /**
   * A comment as the read tools return it.
   *
   * @return array{id: string|null, type: string, body: string, created: string, author: string}
   *   The comment's UUID, type, Markdown body, ISO 8601 time and author name.
   */
  protected function commentItem(ContentEntityInterface $comment): array {
    return [
      'id' => $comment->uuid(),
      'type' => (string) $comment->get('type')->value,
      'body' => (string) $comment->get('body')->value,
      'created' => date('c', (int) $comment->get('created')->value),
      'author' => (string) $comment->get('author')->entity?->label(),
    ];
  }

  /**
   * The readable ticket, when the caller may also edit the given fields.
   *
   * @param string $ticket
   *   Identifier or UUID.
   * @param array<string> $fields
   *   The fields the tool writes.
   *
   * @throws \InvalidArgumentException
   */
  protected function writableTicket(string $ticket, array $fields): BbTicketInterface {
    $entity = $this->readableTicket($ticket);
    $writable = $entity->access('update', $this->currentUser);
    foreach ($fields as $field) {
      $writable = $writable && $entity->get($field)->access('edit', $this->currentUser);
    }
    if (!$writable) {
      throw new \InvalidArgumentException(sprintf('You may not change %s of ticket %s.', implode(', ', $fields), $ticket));
    }
    return $entity;
  }

  /**
   * Fails on the first violation of an entity about to be saved.
   *
   * @throws \InvalidArgumentException
   */
  protected function assertValid(ContentEntityInterface $entity): void {
    $violations = $entity->validate();
    if ($violations->count() > 0) {
      $violation = $violations->get(0);
      throw new \InvalidArgumentException(sprintf('%s: %s', $violation->getPropertyPath(), strip_tags((string) $violation->getMessage())));
    }
  }

  /**
   * A priority input checked against the field's allowed values.
   *
   * The field's own violation names no values, so the error lists them.
   *
   * @param int|null $value
   *   The given priority, NULL when left out.
   * @param bool $clearable
   *   Whether 0 clears the priority, as on update.
   *
   * @return int|null
   *   The priority to store, NULL for none or a cleared one.
   *
   * @throws \InvalidArgumentException
   */
  protected function priority(?int $value, bool $clearable): ?int {
    if ($value === NULL || ($clearable && $value === 0)) {
      return NULL;
    }
    // ToolBase's final constructor injects no field manager.
    $allowed = \Drupal::service('entity_field.manager')->getFieldStorageDefinitions('bb_ticket')['priority']->getSetting('allowed_values');
    if (isset($allowed[$value])) {
      return $value;
    }
    $labels = array_map(static fn ($key, $label): string => sprintf('%d (%s)', $key, $label), array_keys($allowed), $allowed);
    $last = array_pop($labels);
    throw new \InvalidArgumentException(sprintf('Priority must be %s or %s%s.', implode(', ', $labels), $last, $clearable ? '; 0 clears it' : ''));
  }

  /**
   * The stored priority as the read and update tools return it.
   */
  protected function priorityOf(BbTicketInterface $ticket): ?int {
    $value = $ticket->get('priority')->value;
    return $value === NULL ? NULL : (int) $value;
  }

  /**
   * A time estimate input in seconds; 0 and NULL mean none.
   *
   * @param int|null $value
   *   The given seconds, NULL when left out.
   * @param bool $clearable
   *   Whether the message names 0 as clearing, as on update.
   *
   * @return int|null
   *   The seconds to store, NULL for none.
   *
   * @throws \InvalidArgumentException
   */
  protected function timeEstimate(?int $value, bool $clearable): ?int {
    // The upper bound is the integer column's.
    if ($value !== NULL && ($value < 0 || $value > 2147483647)) {
      throw new \InvalidArgumentException('Time estimate must be whole seconds from 0 to 2147483647' . ($clearable ? '; 0 clears it.' : '.'));
    }
    return $value ?: NULL;
  }

  /**
   * The stored origin, NULL when absent or not readable.
   */
  protected function originOf(BbTicketInterface $ticket): ?string {
    return $ticket->get('origin')->access('view', $this->currentUser) ? $ticket->get('origin')->value : NULL;
  }

  /**
   * An origin input as stored: a checked URL, NULL for none.
   *
   * @throws \InvalidArgumentException
   */
  protected function origin(?string $value): ?string {
    return OriginUrl::clean($value ?? '') ?: NULL;
  }

  /**
   * The stored time estimate in seconds as the read and update tools return it.
   */
  protected function timeEstimateOf(BbTicketInterface $ticket): ?int {
    $value = $ticket->get('time_estimate')->value;
    return $value === NULL ? NULL : (int) $value;
  }

  /**
   * The term of this vocabulary and name in the workspace, created if missing.
   *
   * Server side of the CLI's `*_names` flags: scoped to the workspace and
   * created there on first use when the caller may create terms.
   *
   * @throws \InvalidArgumentException
   */
  protected function term(?BbWorkspaceInterface $workspace, string $vid, string $name): ContentEntityInterface {
    // Renamed to ship; refused so first use cannot recreate the old term.
    $retired = ['type' => 'deployment', 'recipe' => 'deploy-and-release'][$vid] ?? NULL;
    if ($retired !== NULL && BbTerm::keyOf($name) === BbTerm::keyOf($retired)) {
      throw new \InvalidArgumentException(sprintf('The %s %s is now ship.', $vid, $retired));
    }
    $storage = $this->entities()->getStorage('bb_term');
    $ids = $this->termIds($workspace, $vid, [$name]);
    if (!$ids && $vid === 'label' && $workspace !== NULL) {
      // A renamed label keeps the key its old name maps to; reuse it.
      $ids = $storage->getQuery()->accessCheck(TRUE)->condition('vid', 'label')
        ->condition('workspace_id', $workspace->id())->condition('key', BbTerm::keyOf($name))->range(0, 1)->execute();
    }
    if ($ids) {
      $term = $storage->load(reset($ids));
      assert($term instanceof ContentEntityInterface);
      return $term;
    }
    if ($workspace === NULL || !$this->entities()->getAccessControlHandler('bb_term')->createAccess($vid, $this->currentUser)) {
      throw new \InvalidArgumentException(sprintf('The %s %s does not exist and you may not create it.', $vid, $name));
    }
    $term = $storage->create(['vid' => $vid, 'name' => $name, 'workspace_id' => $workspace->id()]);
    assert($term instanceof ContentEntityInterface);
    $this->assertValid($term);
    $term->save();
    return $term;
  }

  /**
   * The ids of existing terms with these names in the workspace vocabulary.
   *
   * @param \Drupal\bb_core\Entity\BbWorkspaceInterface|null $workspace
   *   The workspace; none matches nothing.
   * @param string $vid
   *   The vocabulary.
   * @param array<string> $names
   *   Term names, matched as the name field compares them.
   *
   * @return array<int|string, int|string>
   *   The matching term ids.
   */
  protected function termIds(?BbWorkspaceInterface $workspace, string $vid, array $names): array {
    return $workspace === NULL || !$names ? [] : $this->entities()->getStorage('bb_term')->getQuery()->accessCheck(TRUE)
      ->condition('vid', $vid)
      ->condition('name', $names, 'IN')
      ->condition('workspace_id', $workspace->id())
      ->execute();
  }

  /**
   * An account as the ticket tools return people, mail only when viewable.
   *
   * @return array<string, mixed>
   *   The person: uuid, name, mail and service_account.
   */
  protected function person(EntityInterface $account): array {
    assert($account instanceof UserInterface);
    return [
      'uuid' => $account->uuid(),
      'name' => $account->getDisplayName(),
      'mail' => $account->get('mail')->access('view', $this->currentUser) ? $account->get('mail')->value : NULL,
      // Marker read by name: bb_api_key declares it and depends on bb_core.
      'service_account' => $account->hasField('bb_service_workspace') && !$account->get('bb_service_workspace')->isEmpty(),
    ];
  }

  /**
   * Readable reviewers and assignee, with mail checked on each user field.
   *
   * @return array<string, mixed>
   *   People in the read/update contract.
   */
  protected function ticketPeople(BbTicketInterface $ticket): array {
    $person = $this->person(...);
    $reviewers = $ticket->get('reviewers');
    $assignee = $ticket->get('assignee_user_id');
    return [
      'reviewers' => $reviewers->access('view', $this->currentUser) ? array_map($person, $reviewers->referencedEntities()) : [],
      'assignee' => $assignee->access('view', $this->currentUser) && $assignee->entity ? $person($assignee->entity) : NULL,
    ];
  }

  /**
   * Assigns the active account of this UUID when the field's rule allows.
   *
   * The assignee field's own validation (ValidReference with its selection
   * handler) decides, as in the web form. Returns whether it was assigned.
   */
  protected function assign(BbTicketInterface $ticket, string $uuid): bool {
    $account = $this->activeAccount($uuid);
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
   * Returns whether it was added.
   */
  protected function addReviewer(BbTicketInterface $ticket, string $uuid): bool {
    $account = $this->activeAccount($uuid);
    if (!$account) {
      return FALSE;
    }
    $reviewers = $ticket->get('reviewers')->getValue();
    if (!in_array($account->id(), array_column($reviewers, 'target_id'))) {
      $ticket->get('reviewers')->appendItem($account->id());
    }
    if ($ticket->get('reviewers')->validate()->count() === 0) {
      return TRUE;
    }
    $ticket->set('reviewers', $reviewers);
    return FALSE;
  }

  /**
   * The active account with this UUID, if any.
   */
  protected function activeAccount(string $uuid): ?UserInterface {
    $account = current($this->entities()->getStorage('user')->loadByProperties(['uuid' => $uuid, 'status' => 1]));
    return $account instanceof UserInterface ? $account : NULL;
  }

}
