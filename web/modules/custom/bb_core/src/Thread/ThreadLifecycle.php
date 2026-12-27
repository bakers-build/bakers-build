<?php

declare(strict_types=1);

namespace Drupal\bb_core\Thread;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Claim\ThreadClaimRules;
use Drupal\bb_core\Conductor\ConductorOwnerAccess;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbThread;
use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * Creates, starts, continues and ends threads: the only way to change one.
 *
 * A thread opens an agent on its runner, a person's own machine. So only the
 * runner's owner may do it, whatever the runner's assignment setting says;
 * leads and administrators are refused too. Every refusal is an
 * \InvalidArgumentException and changes nothing.
 */
final class ThreadLifecycle {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LockBackendInterface $lock,
    private readonly ConductorOwnerAccess $ownerAccess,
  ) {
  }

  /**
   * Creates a thread in the runner's project; it does not start yet.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The acting account, which becomes the owner.
   * @param \Drupal\bb_core\Entity\BbConductorInterface $conductor
   *   The runner.
   * @param string $title
   *   The title.
   * @param \Drupal\bb_core\Entity\BbTicketInterface|null $ticket
   *   The ticket it is about, one of the same project.
   */
  public function create(AccountInterface $account, BbConductorInterface $conductor, string $title, ?BbTicketInterface $ticket = NULL): BbThread {
    $project_id = $conductor->get('project_id')->target_id;
    $this->assertMayRun($account, $conductor, (int) $project_id);
    $title = trim($title);
    if ($title === '' || mb_strlen($title) > BbThread::TITLE_MAX_LENGTH) {
      throw new \InvalidArgumentException(sprintf('A thread needs a title of at most %d characters.', BbThread::TITLE_MAX_LENGTH));
    }
    if ($ticket !== NULL && (!$ticket->access('view', $account) || (int) $ticket->getProjectId() !== (int) $project_id)) {
      throw new \InvalidArgumentException('The ticket is not one of the runner\'s project.');
    }
    $thread = BbThread::create([
      'title' => $title,
      'project_id' => $project_id,
      'ticket_id' => $ticket?->id(),
      'conductor_id' => $conductor->id(),
      'owner_user_id' => $account->id(),
    ]);
    $thread->save();
    return $thread;
  }

  /**
   * Lets the runner claim a new thread.
   */
  public function start(BbThread $thread, AccountInterface $account): BbThread {
    return $this->move($thread, $account, 'start');
  }

  /**
   * Lets the same runner claim an ended thread again.
   */
  public function continue(BbThread $thread, AccountInterface $account): BbThread {
    return $this->move($thread, $account, 'continue');
  }

  /**
   * Ends the thread; ThreadHooks ends its open run with it.
   */
  public function end(BbThread $thread, AccountInterface $account): BbThread {
    return $this->move($thread, $account, 'end');
  }

  /**
   * Applies one transition to the stored thread, alone.
   */
  private function move(BbThread $thread, AccountInterface $account, string $transition): BbThread {
    // The lock of the claim, so no runner takes the thread meanwhile.
    $lock_name = ThreadClaimRules::lock($thread);
    if (!$this->lock->acquire($lock_name, 10.0)) {
      throw new \InvalidArgumentException('The thread is being changed. Try again.');
    }
    try {
      $stored = $this->entityTypeManager->getStorage('bb_thread')->loadUnchanged($thread->id());
      $conductor = $stored instanceof BbThread ? $stored->getConductor() : NULL;
      if (!$stored instanceof BbThread || $conductor === NULL) {
        throw new \InvalidArgumentException('The thread has no runner any more.');
      }
      $this->assertMayRun($account, $conductor, (int) $stored->getProjectId());
      $stored->applyMove($transition);
      $stored->save();
      return $stored;
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Refuses everyone but the runner's owner, and an owner without access.
   */
  private function assertMayRun(AccountInterface $account, BbConductorInterface $conductor, int $project_id): void {
    if (!$conductor->isOwnedBy($account)) {
      throw new \InvalidArgumentException('Only the runner\'s owner may do this.');
    }
    if (!$this->ownerAccess->ownerHasAccess($conductor, $project_id)) {
      throw new \InvalidArgumentException('The runner\'s owner has no access to the project.');
    }
  }

}
