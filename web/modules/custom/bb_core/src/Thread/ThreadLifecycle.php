<?php

declare(strict_types=1);

namespace Drupal\bb_core\Thread;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Claim\ThreadBranchHold;
use Drupal\bb_core\Claim\ThreadClaimRules;
use Drupal\bb_core\Conductor\ConductorOwnerAccess;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbThread;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Ticket\TicketWriter;

/**
 * Creates, changes, moves and deletes threads for the account that asks.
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
    private readonly TicketWriter $ticketWriter,
    private readonly ThreadBranchHold $branchHold,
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
   * @param list<string> $labels
   *   Label names; a missing one is created when the account may.
   * @param bool $worktree
   *   Whether its agent works in its own worktree and branch; else it only
   *   reads, or works in a copy where a label chooses an isolating runtime.
   * @param string $context
   *   What its agent knows from the start.
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  public function create(AccountInterface $account, BbConductorInterface $conductor, string $title, ?BbTicketInterface $ticket = NULL, array $labels = [], bool $worktree = FALSE, string $context = ''): BbThread {
    $project_id = $conductor->get('project_id')->target_id;
    $this->assertMayRun($account, $conductor, (int) $project_id);
    $thread = BbThread::create([
      'title' => $this->validTitle($title),
      'project_id' => $project_id,
      'ticket_id' => $this->validTicket($ticket, $account, (int) $project_id)?->id(),
      'context' => $this->validContext($context),
      'conductor_id' => $conductor->id(),
      'owner_user_id' => $account->id(),
    ]);
    if ($worktree) {
      $thread->set('branch_name', BbThread::BRANCH_PREFIX . substr(str_replace('-', '', (string) $thread->uuid()), 0, 12));
    }
    $this->addLabels($thread, $labels, $account);
    $thread->save();
    return $thread;
  }

  /**
   * The trimmed title.
   */
  private function validTitle(string $title): string {
    $title = trim($title);
    if ($title === '' || mb_strlen($title) > BbThread::TITLE_MAX_LENGTH) {
      throw new \InvalidArgumentException(sprintf('A thread needs a title of at most %d characters.', BbThread::TITLE_MAX_LENGTH));
    }
    return $title;
  }

  /**
   * The trimmed context, or NULL when it is empty.
   */
  private function validContext(string $context): ?string {
    $context = trim($context);
    if (mb_strlen($context) > BbThread::CONTEXT_MAX_LENGTH) {
      throw new \InvalidArgumentException(sprintf('The context of a thread has at most %d characters.', BbThread::CONTEXT_MAX_LENGTH));
    }
    return $context === '' ? NULL : $context;
  }

  /**
   * The ticket, when the account reads it and it is one of the project.
   */
  private function validTicket(?BbTicketInterface $ticket, AccountInterface $account, int $project_id): ?BbTicketInterface {
    if ($ticket !== NULL && (!$ticket->access('view', $account) || (int) $ticket->getProjectId() !== $project_id)) {
      throw new \InvalidArgumentException('The ticket is not one of the runner\'s project.');
    }
    return $ticket;
  }

  /**
   * Lets the runner claim a new thread; its labels are fixed from then on.
   *
   * It comes back ended when a label was renamed or deleted meanwhile.
   *
   * @param \Drupal\bb_core\Entity\BbThread $thread
   *   The thread.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The acting account.
   * @param list<string> $labels
   *   Label names to add; a missing one is created when the account may.
   */
  public function start(BbThread $thread, AccountInterface $account, array $labels = []): BbThread {
    return $this->move($thread, $account, 'start', $labels);
  }

  /**
   * Ends the thread; ThreadHooks ends its open run with it.
   */
  public function end(BbThread $thread, AccountInterface $account): BbThread {
    return $this->move($thread, $account, 'end');
  }

  /**
   * Lets the runner open an ended thread again, with its own conversation.
   *
   * Like a start, it comes back ended when a label was renamed meanwhile.
   */
  public function resume(BbThread $thread, AccountInterface $account): BbThread {
    return $this->move($thread, $account, 'resume');
  }

  /**
   * Changes the title, and ticket and context while the thread is new.
   *
   * @param \Drupal\bb_core\Entity\BbThread $thread
   *   The thread.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The acting account.
   * @param array{title?: string, ticket?: \Drupal\bb_core\Entity\BbTicketInterface|null, context?: string} $changes
   *   The new values; what is left out stays.
   */
  public function update(BbThread $thread, AccountInterface $account, array $changes): BbThread {
    return $this->locked($thread, function (BbThread $stored) use ($account, $changes): BbThread {
      $this->assertMayChange($account, $stored);
      if ($stored->getThreadState() !== 'new' && array_diff_key($changes, ['title' => TRUE]) !== []) {
        throw new \InvalidArgumentException('Only a new thread takes another ticket or context.');
      }
      if (array_key_exists('title', $changes)) {
        $stored->set('title', $this->validTitle($changes['title']));
      }
      if (array_key_exists('ticket', $changes)) {
        $stored->set('ticket_id', $this->validTicket($changes['ticket'], $account, (int) $stored->getProjectId())?->id());
      }
      if (array_key_exists('context', $changes)) {
        $stored->set('context', $this->validContext($changes['context']));
      }
      $stored->save();
      // A run that ends takes no lock, so this save may have undone its end.
      if ($stored->getThreadState() === 'running' && !$this->exists('bb_run', [
        'thread_id' => $stored->id(),
        'state' => BbRunInterface::ACTIVE_STATES,
      ])) {
        $stored->applyMove('end');
        $stored->save();
      }
      return $stored;
    });
  }

  /**
   * Deletes a thread that can have no open agent, and its runs with it.
   *
   * Without a runner nobody closes its last run any more, and the thread's own
   * owner deletes it.
   */
  public function delete(BbThread $thread, AccountInterface $account): void {
    $this->locked($thread, function (BbThread $stored) use ($account): void {
      $orphaned = $stored->getConductor() === NULL;
      if (!$orphaned) {
        $this->assertMayChange($account, $stored);
      }
      elseif ((int) $stored->getOwnerId() !== (int) $account->id()) {
        throw new \InvalidArgumentException('Only the thread\'s owner may do this.');
      }
      if (!in_array($stored->getThreadState(), ['new', 'ended'], TRUE)) {
        throw new \InvalidArgumentException(sprintf('The thread is %s. End it first.', $stored->getThreadState()));
      }
      if (!$orphaned) {
        $this->assertRunsClosed($stored);
      }
      $stored->delete();
    });
  }

  /**
   * Applies one transition to the stored thread, alone.
   *
   * @param \Drupal\bb_core\Entity\BbThread $thread
   *   The thread.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The acting account.
   * @param string $transition
   *   The transition.
   * @param list<string> $labels
   *   Label names to add with it.
   */
  private function move(BbThread $thread, AccountInterface $account, string $transition, array $labels = []): BbThread {
    return $this->locked($thread, function (BbThread $stored) use ($account, $transition, $labels): BbThread {
      $this->assertMayChange($account, $stored);
      // Before the move, which would stay on the cached thread when refused.
      if ($transition === 'resume') {
        $this->assertResumable($stored);
      }
      $stored->applyMove($transition);
      $this->addLabels($stored, $labels, $account);
      $names = [];
      foreach ($stored->get('labels')->referencedEntities() as $label) {
        $names[$label->id()] = $label->label();
      }
      $stored->save();
      // ThreadHooks finds only started threads, so it missed an earlier rename.
      if ($transition !== 'end' && !$this->areNamed($names)) {
        $stored->applyMove('end');
        $stored->save();
      }
      return $stored;
    });
  }

  /**
   * Runs a change on the stored thread, alone.
   *
   * @param \Drupal\bb_core\Entity\BbThread $thread
   *   The thread.
   * @param callable(\Drupal\bb_core\Entity\BbThread): T $change
   *   The change; it gets the stored thread.
   *
   * @return T
   *   What the change returns.
   *
   * @template T
   */
  private function locked(BbThread $thread, callable $change): mixed {
    // The lock of the claim, so no runner takes the thread meanwhile.
    $lock_name = ThreadClaimRules::lock($thread);
    if (!$this->lock->acquire($lock_name, 10.0)) {
      throw new \InvalidArgumentException('The thread is being changed. Try again.');
    }
    try {
      $stored = $this->entityTypeManager->getStorage('bb_thread')->loadUnchanged($thread->id());
      if (!$stored instanceof BbThread) {
        throw new \InvalidArgumentException('The thread does not exist any more.');
      }
      return $change($stored);
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Refuses a thread whose earlier agent, conversation or branch is not free.
   */
  private function assertResumable(BbThread $thread): void {
    if ($thread->getThreadState() !== 'ended') {
      // The move itself says so.
      return;
    }
    // The runner tells a resume from a start by the thread's earlier runs.
    if (!$this->exists('bb_run', ['thread_id' => $thread->id()])) {
      throw new \InvalidArgumentException('The thread never ran, so there is nothing to resume. Create a new thread.');
    }
    $this->assertRunsClosed($thread);
    $branch = $thread->getBranchName();
    if ($branch !== NULL && $this->exists('bb_ticket', [
      'branch_name' => $branch,
      'project_id' => $thread->getProjectId(),
    ])) {
      throw new \InvalidArgumentException(sprintf('A ticket has the thread\'s branch %s, so its work goes on there.', $branch));
    }
  }

  /**
   * Refuses a thread whose earlier agent may still be open.
   */
  private function assertRunsClosed(BbThread $thread): void {
    if ($this->branchHold->hasUnclosedRun($thread)) {
      throw new \InvalidArgumentException('The runner did not close the thread\'s last run yet. Try again once it has.');
    }
  }

  /**
   * Whether an entity has these values, whoever may read it.
   *
   * @param string $type
   *   The entity type.
   * @param array<string, int|string|list<string>|null> $values
   *   The values by field; a list matches any of its values.
   */
  private function exists(string $type, array $values): bool {
    $query = $this->entityTypeManager->getStorage($type)->getQuery()->accessCheck(FALSE)->range(0, 1);
    foreach ($values as $field => $value) {
      $query->condition($field, $value, is_array($value) ? 'IN' : NULL);
    }
    return $query->execute() !== [];
  }

  /**
   * Whether the stored labels still have these names.
   *
   * @param array<int|string, string|\Stringable|null> $names
   *   The names by label id.
   */
  private function areNamed(array $names): bool {
    $storage = $this->entityTypeManager->getStorage('bb_term');
    return array_all($names, static fn (string|\Stringable|null $name, int|string $id): bool => $storage->loadUnchanged($id)?->label() === $name);
  }

  /**
   * Adds labels of the project's workspace to the unsaved thread.
   *
   * @param \Drupal\bb_core\Entity\BbThread $thread
   *   The thread.
   * @param list<string> $names
   *   The label names.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The acting account.
   */
  private function addLabels(BbThread $thread, array $names, AccountInterface $account): void {
    $project = $thread->get('project_id')->entity;
    $workspace = $project instanceof BbProjectInterface ? $project->getGroup()?->getWorkspace() : NULL;
    $ids = array_column($thread->get('labels')->getValue(), 'target_id');
    foreach ($names as $name) {
      $label = $this->ticketWriter->term($workspace, 'label', $name, $account);
      // A ticket follows a renamed label; here it would choose another agent.
      if ($label->label() !== $name) {
        throw new \InvalidArgumentException(sprintf('The label %s is named %s here.', $name, $label->label()));
      }
      $ids[] = $label->id();
    }
    $thread->set('labels', array_values(array_unique($ids)));
  }

  /**
   * Refuses everyone but the owner of the runner the thread still has.
   */
  private function assertMayChange(AccountInterface $account, BbThread $thread): void {
    $conductor = $thread->getConductor() ?? throw new \InvalidArgumentException('The thread has no runner any more.');
    $this->assertMayRun($account, $conductor, (int) $thread->getProjectId());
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
