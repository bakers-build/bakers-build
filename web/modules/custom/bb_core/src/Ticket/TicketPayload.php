<?php

declare(strict_types=1);

namespace Drupal\bb_core\Ticket;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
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
      $parents = $this->readable(array_merge(...array_map(fn (BbTicketInterface $ticket): array => $this->ids($ticket, 'parent_id'), array_values($tickets))), $viewer);
      return array_map(function (BbTicketInterface $ticket) use ($viewer, $profile, $parents): array {
        $parent = $parents[$ticket->get('parent_id')->target_id ?? 0] ?? NULL;
        return match ($profile) {
          'full' => $this->full($ticket, $parent, $viewer),
          'summary' => $this->summary($ticket, $parent, $viewer),
          default => throw new \InvalidArgumentException(sprintf('Unknown ticket profile %s.', $profile)),
        };
      }, $tickets);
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
    $links = $ticket->get('links');
    return [
      'id' => $ticket->uuid(),
      'identifier' => $ticket->getIdentifier(),
      'title' => $ticket->getTitle(),
      'url' => $ticket->toUrl()->setAbsolute()->toString(),
      'origin' => $ticket->get('origin')->access('view', $viewer) ? $ticket->get('origin')->value : NULL,
      'state' => (string) $ticket->get('state')->value,
      'links' => array_map(static fn (array $link): array => [
        'uri' => $link['uri'],
        'title' => (string) $link['title'],
      ], $links->access('view', $viewer) ? $links->getValue() : []),
      'labels' => $this->labels($ticket, 'labels'),
      'frozen' => $ticket->isFrozen(),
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
      'frozen_at' => $this->time($ticket->getFrozenAt()),
      'parent' => $parent?->uuid(),
      'closed' => $ticket->isClosed(),
      'ticket_type' => $ticket->get('ticket_type')->entity?->label(),
      'changed' => $this->time($ticket->get('changed')->value),
    ];
  }

  /**
   * Every field.
   *
   * @return array<string, mixed>
   *   Values keyed by output name.
   */
  private function full(BbTicketInterface $ticket, ?BbTicketInterface $parent, AccountInterface $viewer): array {
    $conductor = $ticket->get('conductor_id')->entity;
    $importer = $ticket->get('imported_by')->entity;
    $reviewers = $ticket->get('reviewers');
    $assignee = $ticket->get('assignee_user_id');
    $metrics = $ticket->get('metrics');
    $blocks = $this->entityTypeManager->getStorage('bb_ticket')->getQuery()->accessCheck(TRUE)
      ->condition('blocked_by', $ticket->id())
      ->sort('id')
      ->execute();
    return $this->common($ticket, $viewer) + [
      'reviewers' => $reviewers->access('view', $viewer) ? array_map(fn (EntityInterface $account): array => $this->person($account, $viewer), $reviewers->referencedEntities()) : [],
      'assignee' => $assignee->access('view', $viewer) && $assignee->entity ? $this->person($assignee->entity, $viewer) : NULL,
      'number' => $this->integer($ticket, 'number'),
      'created' => $this->time($ticket->get('created')->value),
      'changed' => $this->time($ticket->get('changed')->value),
      'import' => $ticket->get('imported_at')->isEmpty() ? NULL : [
        'by' => $importer ? $this->person($importer, $viewer) : NULL,
        'at' => $this->time($ticket->get('imported_at')->value),
        'author' => $ticket->get('imported_author')->value,
      ],
      'workflow' => $ticket->getWorkflow(),
      'description' => $ticket->get('description')->value,
      'type' => $ticket->get('ticket_type')->entity?->label(),
      'recipe' => $ticket->get('recipe')->entity?->label(),
      'project' => $ticket->get('project_id')->entity?->uuid(),
      'branch_name' => $ticket->get('branch_name')->value,
      'base_branch' => $ticket->get('base_branch')->value,
      'target_branch' => $ticket->get('target_branch')->value,
      'conductor' => $conductor?->access('view', $viewer) ? $conductor->uuid() : NULL,
      'priority' => $this->integer($ticket, 'priority'),
      'time_estimate' => $this->integer($ticket, 'time_estimate'),
      'environments' => $this->labels($ticket, 'environments'),
      'referenced_tickets' => array_column($this->rows($this->ids($ticket, 'referenced_tickets'), $viewer), 'identifier'),
      'metrics' => $metrics->access('view', $viewer) ? array_map(static fn (array $row): array => [
        'name' => $row['name'],
        'value' => (float) $row['value'],
        'unit' => $row['unit'] ?? NULL,
      ], $metrics->getValue()) : NULL,
      'blocked_by' => $ticket->get('blocked_by')->access('view', $viewer) ? $this->rows($ticket->getBlockedByIds(), $viewer) : [],
      'parent' => $parent ? $this->row($parent) : NULL,
      'children' => $this->rows($this->ids($ticket, 'sub_tickets'), $viewer),
      'blocks' => $this->rows($blocks, $viewer),
      'deployments' => $this->deployments($ticket),
    ];
  }

  /**
   * The readable ship tickets of this ticket, with their environments.
   *
   * @return array<array{identifier: string, environments: array<string>}>
   *   One row per deployment.
   */
  private function deployments(BbTicketInterface $ticket): array {
    // A new list: the ticket's own keeps what its first reader could see.
    $deployments = $this->fieldTypes->createFieldItemList($ticket, 'deployments');
    assert($deployments instanceof EntityReferenceFieldItemListInterface);
    $rows = [];
    foreach ($deployments->referencedEntities() as $deployment) {
      assert($deployment instanceof BbTicketInterface);
      $rows[] = [
        'identifier' => $deployment->getIdentifier(),
        'environments' => $this->labels($deployment, 'environments'),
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
   * The readable tickets of these ids as rows.
   *
   * @param array<int|string> $ids
   *   Ticket ids, in the order to return.
   * @param \Drupal\Core\Session\AccountInterface $viewer
   *   The viewer, now the current user.
   *
   * @return array<array{identifier: string, title: string, state: string}>
   *   One row per readable ticket.
   */
  private function rows(array $ids, AccountInterface $viewer): array {
    return array_values(array_map($this->row(...), $this->readable($ids, $viewer)));
  }

  /**
   * A related ticket.
   *
   * @return array{identifier: string, title: string, state: string}
   *   Its identifier, title and state.
   */
  private function row(BbTicketInterface $ticket): array {
    return [
      'identifier' => $ticket->getIdentifier(),
      'title' => $ticket->getTitle(),
      'state' => (string) $ticket->get('state')->value,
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
   * The ids a reference field holds.
   *
   * @return array<int|string>
   *   Target ids, in stored order.
   */
  private function ids(BbTicketInterface $ticket, string $field): array {
    return array_column($ticket->get($field)->getValue(), 'target_id');
  }

  /**
   * The labels of the entities a reference field holds.
   *
   * @return array<string>
   *   Labels, in stored order.
   */
  private function labels(BbTicketInterface $ticket, string $field): array {
    $list = $ticket->get($field);
    assert($list instanceof EntityReferenceFieldItemListInterface);
    return array_map(static fn (EntityInterface $entity): string => (string) $entity->label(), $list->referencedEntities());
  }

  /**
   * A stored integer, NULL when unset.
   */
  private function integer(BbTicketInterface $ticket, string $field): ?int {
    $value = $ticket->get($field)->value;
    return $value === NULL ? NULL : (int) $value;
  }

  /**
   * A stored timestamp as ISO 8601, NULL when unset.
   */
  private function time(int|string|null $timestamp): ?string {
    return $timestamp === NULL ? NULL : date('c', (int) $timestamp);
  }

}
