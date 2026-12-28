<?php

declare(strict_types=1);

namespace Drupal\bb_core\Ticket;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FieldTypePluginManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\user\UserInterface;

/**
 * Projects tickets into the plain values one viewer may see.
 *
 * The caller decides whether the viewer may read the ticket itself; every
 * field, person and related ticket in it is checked here.
 */
final class TicketPayload {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly FieldTypePluginManagerInterface $fieldTypes,
    private readonly AccountSwitcherInterface $accountSwitcher,
  ) {}

  /**
   * One ticket as the viewer sees it.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   A ticket the viewer may read.
   * @param \Drupal\Core\Session\AccountInterface $viewer
   *   Whose access decides, whoever is logged in.
   * @param string $profile
   *   Either `full` for every field or `summary` for a list row.
   *
   * @return array<string, mixed>
   *   Values keyed by output name.
   *
   * @throws \InvalidArgumentException
   */
  public function project(BbTicketInterface $ticket, AccountInterface $viewer, string $profile = 'full'): array {
    return $this->projectMultiple([$ticket], $viewer, $profile)[0];
  }

  /**
   * Several tickets as the viewer sees them, their parents loaded once.
   *
   * @param array<\Drupal\bb_core\Entity\BbTicketInterface> $tickets
   *   Tickets the viewer may read.
   * @param \Drupal\Core\Session\AccountInterface $viewer
   *   Whose access decides, whoever is logged in.
   * @param string $profile
   *   Either `full` or `summary`.
   *
   * @return array<array<string, mixed>>
   *   One projection per ticket, under the given keys.
   *
   * @throws \InvalidArgumentException
   */
  public function projectMultiple(array $tickets, AccountInterface $viewer, string $profile = 'full'): array {
    // Scoped queries follow the current user only.
    $this->accountSwitcher->switchTo($viewer);
    try {
      $parentIds = array_map(fn (BbTicketInterface $ticket): int => (int) ($this->ids($ticket, 'parent_id', $viewer)[0] ?? 0), $tickets);
      $parents = $this->readable(array_filter($parentIds), $viewer);
      $rows = [];
      foreach ($tickets as $key => $ticket) {
        $parent = $parents[$parentIds[$key]] ?? NULL;
        $rows[$key] = match ($profile) {
          'full' => $this->full($ticket, $parent, $viewer),
          'summary' => $this->summary($ticket, $parent, $viewer),
          default => throw new \InvalidArgumentException(sprintf('Unknown ticket profile %s.', $profile)),
        };
      }
      return $rows;
    }
    finally {
      $this->accountSwitcher->switchBack();
    }
  }

  /**
   * The fields both profiles hold.
   *
   * @return array<string, mixed>
   *   Values keyed by output name.
   */
  private function common(BbTicketInterface $ticket, AccountInterface $viewer): array {
    return [
      'id' => $this->text($ticket, 'uuid', $viewer),
      'identifier' => $this->text($ticket, 'identifier', $viewer),
      'title' => $this->text($ticket, 'title', $viewer),
      'url' => $ticket->toUrl()->setAbsolute()->toString(),
      'origin' => $this->visible($ticket, 'origin', $viewer)?->value,
      'state' => $this->text($ticket, 'state', $viewer),
      'links' => array_map(static fn (array $link): array => [
        'uri' => $link['uri'],
        'title' => (string) $link['title'],
      ], $this->visible($ticket, 'links', $viewer)?->getValue() ?? []),
      'labels' => $this->labels($ticket, 'labels', $viewer),
      'frozen' => $this->flag($ticket, 'frozen', $viewer),
    ];
  }

  /**
   * The list row.
   *
   * @return array<string, mixed>
   *   Values keyed by output name.
   */
  private function summary(BbTicketInterface $ticket, ?BbTicketInterface $parent, AccountInterface $viewer): array {
    return $this->common($ticket, $viewer) + [
      'frozen_at' => $this->time($ticket, 'frozen_at', $viewer),
      'parent' => $parent === NULL ? NULL : $this->text($parent, 'uuid', $viewer),
      'closed' => $this->flag($ticket, 'closed', $viewer),
      'ticket_type' => $this->visible($ticket, 'ticket_type', $viewer)?->entity?->label(),
      'changed' => $this->time($ticket, 'changed', $viewer),
    ];
  }

  /**
   * Every field.
   *
   * @return array<string, mixed>
   *   Values keyed by output name.
   */
  private function full(BbTicketInterface $ticket, ?BbTicketInterface $parent, AccountInterface $viewer): array {
    $conductor = $this->visible($ticket, 'conductor_id', $viewer)?->entity;
    $assignee = $this->visible($ticket, 'assignee_user_id', $viewer)?->entity;
    $metrics = $this->visible($ticket, 'metrics', $viewer);
    return $this->common($ticket, $viewer) + [
      'reviewers' => array_map(fn (EntityInterface $account): array => $this->person($account, $viewer), $this->entities($ticket, 'reviewers', $viewer)),
      'assignee' => $assignee ? $this->person($assignee, $viewer) : NULL,
      'number' => $this->integer($ticket, 'number', $viewer),
      'created' => $this->time($ticket, 'created', $viewer),
      'changed' => $this->time($ticket, 'changed', $viewer),
      'import' => $this->import($ticket, $viewer),
      'workflow' => $this->text($ticket, 'workflow', $viewer),
      'description' => $this->visible($ticket, 'description', $viewer)?->value,
      'type' => $this->visible($ticket, 'ticket_type', $viewer)?->entity?->label(),
      'recipe' => $this->visible($ticket, 'recipe', $viewer)?->entity?->label(),
      'project' => $this->visible($ticket, 'project_id', $viewer)?->entity?->uuid(),
      'branch_name' => $this->visible($ticket, 'branch_name', $viewer)?->value,
      'base_branch' => $this->visible($ticket, 'base_branch', $viewer)?->value,
      'target_branch' => $this->visible($ticket, 'target_branch', $viewer)?->value,
      'conductor' => $conductor?->access('view', $viewer) ? $conductor->uuid() : NULL,
      'priority' => $this->integer($ticket, 'priority', $viewer),
      'time_estimate' => $this->integer($ticket, 'time_estimate', $viewer),
      'environments' => $this->labels($ticket, 'environments', $viewer),
      'referenced_tickets' => $this->identifiers($this->ids($ticket, 'referenced_tickets', $viewer), $viewer),
      'metrics' => $metrics === NULL ? NULL : array_map(static fn (array $row): array => [
        'name' => $row['name'],
        'value' => (float) $row['value'],
        'unit' => $row['unit'] ?? NULL,
      ], $metrics->getValue()),
      'blocked_by' => $this->rows($this->readable($this->ids($ticket, 'blocked_by', $viewer), $viewer), $viewer),
      'parent' => $parent ? $this->row($parent, $viewer) : NULL,
      'children' => $this->rows($this->readable($this->ids($ticket, 'sub_tickets', $viewer), $viewer), $viewer),
      'blocks' => $this->rows($this->waiting($ticket, $viewer), $viewer),
      'deployments' => $this->deployments($ticket, $viewer),
      'milestone' => $this->milestone($ticket, $viewer),
    ];
  }

  /**
   * The milestone the ticket works towards, its own or an ancestor's.
   *
   * @return array{uuid: string|null, name: string, date: string|null, inherited: bool}|null
   *   The milestone, NULL when none is readable.
   */
  private function milestone(BbTicketInterface $ticket, AccountInterface $viewer): ?array {
    $own = $this->visible($ticket, 'milestone_id', $viewer);
    $milestone = $own === NULL ? NULL : $ticket->getMilestone();
    if ($own === NULL || !$milestone?->access('view', $viewer)) {
      return NULL;
    }
    return [
      'uuid' => $milestone->uuid(),
      'name' => $milestone->getName(),
      'date' => $milestone->getDate(),
      'inherited' => $own->target_id != $milestone->id(),
    ];
  }

  /**
   * Who imported the ticket and when, NULL when not imported.
   *
   * @return array{by: array<string, mixed>|null, at: string|null, author: string|null}|null
   *   The importer, the time and the original author's name.
   */
  private function import(BbTicketInterface $ticket, AccountInterface $viewer): ?array {
    $at = $this->time($ticket, 'imported_at', $viewer);
    if ($at === NULL) {
      return NULL;
    }
    $importer = $this->visible($ticket, 'imported_by', $viewer)?->entity;
    return [
      'by' => $importer ? $this->person($importer, $viewer) : NULL,
      'at' => $at,
      'author' => $this->visible($ticket, 'imported_author', $viewer)?->value,
    ];
  }

  /**
   * The readable tickets whose visible blockers name this one, oldest first.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbTicketInterface>
   *   The waiting tickets.
   */
  private function waiting(BbTicketInterface $ticket, AccountInterface $viewer): array {
    $ids = $this->entityTypeManager->getStorage('bb_ticket')->getQuery()->accessCheck(TRUE)
      ->condition('blocked_by', $ticket->id())
      ->sort('id')
      ->execute();
    return array_filter($this->readable($ids, $viewer), fn (BbTicketInterface $waiting): bool => $this->visible($waiting, 'blocked_by', $viewer) !== NULL);
  }

  /**
   * The readable ship tickets of this ticket, with their environments.
   *
   * @return array<array{identifier: string|null, environments: array<string>}>
   *   One row per deployment.
   */
  private function deployments(BbTicketInterface $ticket, AccountInterface $viewer): array {
    if ($this->visible($ticket, 'deployments', $viewer) === NULL) {
      return [];
    }
    // A new list: the ticket's own keeps what its first reader could see.
    $deployments = $this->fieldTypes->createFieldItemList($ticket, 'deployments');
    assert($deployments instanceof EntityReferenceFieldItemListInterface);
    $rows = [];
    foreach ($deployments->referencedEntities() as $deployment) {
      assert($deployment instanceof BbTicketInterface);
      $rows[] = [
        'identifier' => $this->text($deployment, 'identifier', $viewer),
        'environments' => $this->labels($deployment, 'environments', $viewer),
      ];
    }
    return $rows;
  }

  /**
   * The tickets of these ids the viewer may read, in the given order.
   *
   * @param array<int|string> $ids
   *   Ticket ids.
   * @param \Drupal\Core\Session\AccountInterface $viewer
   *   The viewer, now the current user.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbTicketInterface>
   *   Readable tickets keyed by id.
   */
  private function readable(array $ids, AccountInterface $viewer): array {
    if (!$ids) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('bb_ticket');
    // Entity access alone admits other workspaces; the scoped query does not.
    $scoped = array_map('intval', $storage->getQuery()->accessCheck(TRUE)->condition('id', array_unique($ids), 'IN')->execute());
    return array_filter(
      $storage->loadMultiple(array_intersect($ids, $scoped)),
      static fn (EntityInterface $ticket): bool => $ticket instanceof BbTicketInterface && $ticket->access('view', $viewer),
    );
  }

  /**
   * The identifiers of the readable tickets of these ids.
   *
   * @param array<int|string> $ids
   *   Ticket ids, in the order to return.
   * @param \Drupal\Core\Session\AccountInterface $viewer
   *   The viewer, now the current user.
   *
   * @return array<string>
   *   The identifiers the viewer may see.
   */
  private function identifiers(array $ids, AccountInterface $viewer): array {
    $identifiers = array_map(fn (BbTicketInterface $ticket): ?string => $this->text($ticket, 'identifier', $viewer), $this->readable($ids, $viewer));
    return array_values(array_filter($identifiers, static fn (?string $identifier): bool => $identifier !== NULL));
  }

  /**
   * These tickets as rows.
   *
   * @param array<int|string, \Drupal\bb_core\Entity\BbTicketInterface> $tickets
   *   Readable tickets, in the order to return.
   * @param \Drupal\Core\Session\AccountInterface $viewer
   *   The viewer.
   *
   * @return array<array{identifier: string|null, title: string|null, state: string|null}>
   *   One row per ticket.
   */
  private function rows(array $tickets, AccountInterface $viewer): array {
    return array_values(array_map(fn (BbTicketInterface $ticket): array => $this->row($ticket, $viewer), $tickets));
  }

  /**
   * A related ticket.
   *
   * @return array{identifier: string|null, title: string|null, state: string|null}
   *   Its identifier, title and state.
   */
  private function row(BbTicketInterface $ticket, AccountInterface $viewer): array {
    return [
      'identifier' => $this->text($ticket, 'identifier', $viewer),
      'title' => $this->text($ticket, 'title', $viewer),
      'state' => $this->text($ticket, 'state', $viewer),
    ];
  }

  /**
   * An account, its mail only when the viewer may see it.
   *
   * @return array<string, mixed>
   *   The person: uuid, name, mail and service_account.
   */
  private function person(EntityInterface $account, AccountInterface $viewer): array {
    assert($account instanceof UserInterface);
    return [
      'uuid' => $account->uuid(),
      'name' => $account->getDisplayName(),
      'mail' => $account->get('mail')->access('view', $viewer) ? $account->get('mail')->value : NULL,
      // Marker read by name: bb_api_key declares it and depends on bb_core.
      'service_account' => $account->hasField('bb_service_workspace') && !$account->get('bb_service_workspace')->isEmpty(),
    ];
  }

  /**
   * The field when the viewer may see it, else NULL.
   *
   * Every field of a projected ticket is read through this check.
   *
   * @return \Drupal\Core\Field\FieldItemListInterface|null
   *   The field items.
   */
  private function visible(BbTicketInterface $ticket, string $field, AccountInterface $viewer): ?FieldItemListInterface {
    $items = $ticket->get($field);
    return $items->access('view', $viewer) ? $items : NULL;
  }

  /**
   * The ids a reference field holds.
   *
   * @return array<int|string>
   *   Target ids, in stored order.
   */
  private function ids(BbTicketInterface $ticket, string $field, AccountInterface $viewer): array {
    return array_column($this->visible($ticket, $field, $viewer)?->getValue() ?? [], 'target_id');
  }

  /**
   * The entities a reference field holds.
   *
   * @return array<\Drupal\Core\Entity\EntityInterface>
   *   The entities, in stored order.
   */
  private function entities(BbTicketInterface $ticket, string $field, AccountInterface $viewer): array {
    $list = $this->visible($ticket, $field, $viewer);
    assert($list === NULL || $list instanceof EntityReferenceFieldItemListInterface);
    return $list?->referencedEntities() ?? [];
  }

  /**
   * The labels of the entities a reference field holds.
   *
   * @return array<string>
   *   Labels, in stored order.
   */
  private function labels(BbTicketInterface $ticket, string $field, AccountInterface $viewer): array {
    return array_map(static fn (EntityInterface $entity): string => (string) $entity->label(), $this->entities($ticket, $field, $viewer));
  }

  /**
   * A field every ticket has, as a string; NULL only when not visible.
   */
  private function text(BbTicketInterface $ticket, string $field, AccountInterface $viewer): ?string {
    $items = $this->visible($ticket, $field, $viewer);
    return $items === NULL ? NULL : (string) $items->value;
  }

  /**
   * A stored flag; NULL only when not visible.
   */
  private function flag(BbTicketInterface $ticket, string $field, AccountInterface $viewer): ?bool {
    $items = $this->visible($ticket, $field, $viewer);
    return $items === NULL ? NULL : (bool) $items->value;
  }

  /**
   * A stored integer, NULL when unset.
   */
  private function integer(BbTicketInterface $ticket, string $field, AccountInterface $viewer): ?int {
    $value = $this->visible($ticket, $field, $viewer)?->value;
    return $value === NULL ? NULL : (int) $value;
  }

  /**
   * A stored timestamp as ISO 8601, NULL when unset.
   */
  private function time(BbTicketInterface $ticket, string $field, AccountInterface $viewer): ?string {
    $timestamp = $this->integer($ticket, $field, $viewer);
    return $timestamp === NULL ? NULL : date('c', $timestamp);
  }

}
