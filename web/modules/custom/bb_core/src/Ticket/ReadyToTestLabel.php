<?php

declare(strict_types=1);

namespace Drupal\bb_core\Ticket;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_core\Access\WorkspaceResolverInterface;
use Drupal\bb_core\Entity\BbTerm;
use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * The `ready-to-test` status label: a ticket is ready for its reviewers.
 *
 * An ordinary workspace label, created on first use. A published testing
 * instruction adds it; a state change into anything but review removes it.
 */
final class ReadyToTestLabel {

  /**
   * The label's name; its key is BbTerm::keyOf() of it.
   */
  public const NAME = 'ready-to-test';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly WorkspaceResolverInterface $workspaceResolver,
  ) {}

  /**
   * Whether the ticket carries the label.
   */
  public static function has(BbTicketInterface $ticket): bool {
    foreach ($ticket->get('labels')->referencedEntities() as $term) {
      if ($term->get('key')->value === BbTerm::keyOf(self::NAME)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The ticket's Testing tab, where a reviewer finds what to test.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param array<string, mixed> $options
   *   URL options, such as absolute.
   */
  public static function testingUrl(BbTicketInterface $ticket, array $options = []): string {
    // The tab's view route sits directly below the ticket's own address.
    return $ticket->toUrl('canonical', $options)->toString() . '/testing';
  }

  /**
   * Adds the label to the unsaved ticket; FALSE when it had it or has no home.
   */
  public function add(BbTicketInterface $ticket): bool {
    $workspace = $this->workspaceResolver->resolve($ticket);
    if ($workspace === NULL || self::has($ticket)) {
      return FALSE;
    }
    $storage = $this->entityTypeManager->getStorage('bb_term');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('vid', 'label')
      ->condition('workspace_id', $workspace->id())->condition('key', BbTerm::keyOf(self::NAME))
      ->range(0, 1)->execute();
    $term = $ids ? $storage->load(reset($ids)) : NULL;
    if ($term === NULL) {
      $term = $storage->create(['vid' => 'label', 'name' => self::NAME, 'workspace_id' => $workspace->id()]);
      $term->save();
    }
    $ticket->get('labels')->appendItem(['target_id' => $term->id()]);
    return TRUE;
  }

  /**
   * Removes the label from the unsaved ticket.
   */
  public function remove(BbTicketInterface $ticket): void {
    $kept = array_filter(
      $ticket->get('labels')->referencedEntities(),
      static fn ($term): bool => $term->get('key')->value !== BbTerm::keyOf(self::NAME),
    );
    $ticket->set('labels', array_values($kept));
  }

}
