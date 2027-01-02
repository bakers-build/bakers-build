<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Ticket\TicketOutputFields;
use Drupal\bb_core\Ticket\TicketPayload;
use Drupal\bb_core\Ticket\TicketWriter;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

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
   * The projection of tickets the tools return.
   */
  protected function payload(): TicketPayload {
    return \Drupal::service('bb_core.ticket_payload');
  }

  /**
   * The ticket fields this tool returns, as the caller may see them.
   *
   * @return array<string, mixed>
   *   Values keyed by output name.
   */
  protected function ticketOutput(BbTicketInterface $ticket): array {
    return TicketOutputFields::pick($this->getPluginId(), $this->payload()->project($ticket, $this->currentUser));
  }

  /**
   * The service that looks up and saves tickets.
   */
  protected function writer(): TicketWriter {
    return \Drupal::service('bb_core.ticket_writer');
  }

  /**
   * The readable ticket, or an input error naming the value.
   *
   * @throws \InvalidArgumentException
   */
  protected function readableTicket(string $ticket): BbTicketInterface {
    return $this->writer()->ticket($ticket, $this->currentUser);
  }

  /**
   * Which people given for a new ticket were not saved on it.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The saved ticket.
   * @param array<string, mixed> $values
   *   The tool inputs.
   *
   * @return array{bool, bool}
   *   Whether the assignee, and whether a reviewer, was left out.
   */
  protected function leftOut(BbTicketInterface $ticket, array $values): array {
    $missing = static fn (string $field, array $uuids): bool => array_diff(
      array_map(strtolower(...), $uuids),
      array_map(static fn ($user): string => (string) $user->uuid(), $ticket->get($field)->referencedEntities()),
    ) !== [];
    return [
      $missing('assignee_user_id', array_filter([$values['assignee'] ?? ''])),
      $missing('reviewers', $values['reviewers'] ?? []),
    ];
  }

  /**
   * A comment as the read tools return it.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $comment
   *   The comment.
   * @param int|null $successor
   *   The id of the comment that replaced it, if one did.
   *
   * @return array{id: string|null, type: string, body: string, created: string, author: string, replaces?: string, replaced_by?: string}
   *   The comment's UUID, type, Markdown body, ISO 8601 time and author name,
   *   and the UUIDs of its predecessor and successor when it has them.
   */
  protected function commentItem(ContentEntityInterface $comment, ?int $successor = NULL): array {
    $replaced = $comment->get('replaces')->entity;
    return [
      'id' => $comment->uuid(),
      'type' => (string) $comment->get('type')->value,
      'body' => (string) $comment->get('body')->value,
      'created' => date('c', (int) $comment->get('created')->value),
      'author' => (string) $comment->get('author')->entity?->label(),
    ] + array_filter([
      'replaces' => $replaced?->access('view', $this->currentUser) ? $replaced->uuid() : NULL,
      'replaced_by' => $successor === NULL ? NULL : $this->entities()->getStorage('bb_comment')->load($successor)?->uuid(),
    ]);
  }

  /**
   * The ticket's replaced comments, for the caller.
   *
   * @return array<int, int>
   *   Successor comment ids, keyed by the id of the comment they replaced.
   */
  protected function successors(BbTicketInterface $ticket): array {
    return \Drupal::service('bb_core.comment_replacements')->successors((int) $ticket->id());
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
    return $this->writer()->ticket($ticket, $this->currentUser, $fields);
  }

  /**
   * Fails on the first violation of an entity about to be saved.
   *
   * @throws \InvalidArgumentException
   */
  protected function assertValid(ContentEntityInterface $entity): void {
    TicketWriter::assertValid($entity);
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
    return $this->writer()->term($workspace, $vid, $name, $this->currentUser);
  }

}
