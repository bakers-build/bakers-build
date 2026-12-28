<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\bb_core\Entity\BbThread;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Thread\ThreadLifecycle;

/**
 * Resolves a tool's `thread` input and returns threads as tools show them.
 *
 * Users of this trait also use TicketInputTrait for entities().
 */
trait ThreadToolTrait {

  /**
   * The service that creates and moves threads.
   */
  protected function lifecycle(): ThreadLifecycle {
    return \Drupal::service('bb_core.thread_lifecycle');
  }

  /**
   * The readable thread; an unreadable one is reported like an unknown one.
   *
   * @throws \InvalidArgumentException
   */
  protected function readableThread(string $uuid): BbThread {
    $storage = $this->entities()->getStorage('bb_thread');
    $ids = $storage->getQuery()->accessCheck(TRUE)->condition('uuid', $uuid)->range(0, 1)->execute();
    $thread = $ids ? $storage->load(reset($ids)) : NULL;
    if (!$thread instanceof BbThread || !$thread->access('view', $this->currentUser)) {
      throw new \InvalidArgumentException(sprintf('Thread %s does not exist or is not readable.', $uuid));
    }
    return $thread;
  }

  /**
   * The output row of a thread.
   *
   * @return array<string, mixed>
   *   Output values keyed by name.
   */
  protected function threadOutput(BbThread $thread): array {
    $ticket = $thread->get('ticket_id')->entity;
    // Whoever reads the thread reads its runner's name with it.
    $conductor = $thread->getConductor();
    return [
      'uuid' => $thread->uuid(),
      'title' => (string) $thread->label(),
      'state' => $thread->getThreadState(),
      'project' => $thread->get('project_id')->entity?->uuid(),
      'ticket' => $ticket instanceof BbTicketInterface && $ticket->access('view', $this->currentUser) ? $ticket->getIdentifier() : NULL,
      'conductor' => $conductor?->uuid(),
      'conductor_label' => $conductor?->label(),
      'owner' => $thread->getOwner()?->getDisplayName(),
      'created' => date('c', (int) $thread->get('created')->value),
    ];
  }

}
