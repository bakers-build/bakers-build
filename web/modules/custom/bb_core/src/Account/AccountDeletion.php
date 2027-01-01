<?php

declare(strict_types=1);

namespace Drupal\bb_core\Account;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\UserSessionRepositoryInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Conductor\ConductorDeactivationReassigner;
use Drupal\bb_core\Conductor\MachineRemovalGuard;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Members\MembershipWriter;
use Drupal\user\UserInterface;

/**
 * Deletes a user account, a person's or a service account's.
 *
 * The one way to remove a user row: UnknownUserHooks refuses every other
 * delete. Callers decide who may delete; what blocks a delete, what goes with
 * the account and what stays is decided here.
 */
final class AccountDeletion {

  /**
   * Content whose author becomes the unknown user, as the form counts it.
   */
  private const array AUTHORED = ['bb_ticket', 'bb_comment', 'bb_run', 'bb_thread', 'bb_track_worklog'];

  /**
   * The account's own records, deleted with it: type => account field.
   */
  private const array PERSONAL = [
    'bb_profile' => 'uid',
    'bb_notification_setting' => 'user_id',
    'social_auth' => 'user_id',
  ];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly LockBackendInterface $lock,
    private readonly UserSessionRepositoryInterface $userSessions,
    private readonly MachineRemovalGuard $machineGuard,
    private readonly MembershipWriter $memberships,
    private readonly UnknownUser $unknownUser,
  ) {}

  /**
   * Why nobody, or not this actor, may ever delete the account.
   */
  public static function protection(UserInterface $user, AccountInterface $actor): ?TranslatableMarkup {
    return match (TRUE) {
      (int) $user->id() <= 1, UnknownUser::matches($user) => new TranslatableMarkup('The site needs this account; it cannot be deleted.'),
      (int) $user->id() === (int) $actor->id() => new TranslatableMarkup('You cannot delete your own account.'),
      default => NULL,
    };
  }

  /**
   * Why the account cannot be deleted now, busy machines aside.
   */
  public function refusal(UserInterface $user, AccountInterface $actor): ?TranslatableMarkup {
    $protection = self::protection($user, $actor);
    if ($protection !== NULL) {
      return $protection;
    }
    $uid = (int) $user->id();
    $kept = $this->ownedBy('bb_workspace', 'owner_user_id', $uid)
      + array_filter($this->workspaces($uid), fn ($workspace): bool => $this->memberships->refusal($workspace, $uid) !== NULL);
    return $kept === [] ? NULL : new TranslatableMarkup('The account owns a workspace or is its last admin: @workspaces. Hand that over first.', ['@workspaces' => self::labels($kept)]);
  }

  /**
   * The machines whose runners keep the account from being deleted.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbMachineInterface>
   *   Machines with an online runner or an active run, keyed by id.
   */
  public function busyMachines(UserInterface $user): array {
    return array_filter($this->machines((int) $user->id()), fn ($machine): bool => $this->machineGuard->blockers($machine) !== []);
  }

  /**
   * What deleting the account changes elsewhere.
   *
   * @return array{workspaces: array<int|string, \Drupal\Core\Entity\ContentEntityInterface>, tickets: array<int|string, \Drupal\bb_core\Entity\BbTicketInterface>, deleted_machines: array<int|string, \Drupal\bb_core\Entity\BbMachineInterface>, disabled_machines: array<int|string, \Drupal\bb_core\Entity\BbMachineInterface>, triggers: array<int|string, \Drupal\Core\Entity\ContentEntityInterface>, networks: array<int|string, \Drupal\Core\Entity\ContentEntityInterface>, private_projects: array<int|string, \Drupal\Core\Entity\ContentEntityInterface>, authored: array<string, int>}
   *   `workspaces` it leaves; `tickets` are the open ones it is assignee,
   *   reviewer or runner owner of; `networks` are the workspaces whose shared
   *   private network it syncs; `private_projects` only it could open;
   *   `authored` counts per type.
   */
  public function effects(UserInterface $user): array {
    $uid = (int) $user->id();
    $machines = $this->machines($uid);
    $disabled = array_filter($machines, $this->machineGuard->hasHistory(...));
    $authored = [];
    foreach (self::AUTHORED as $type) {
      $owner = $this->entityTypeManager->getDefinition($type, FALSE)?->getKey('owner');
      $count = $owner ? (int) $this->entityTypeManager->getStorage($type)->getQuery()->accessCheck(FALSE)->condition($owner, $uid)->count()->execute() : 0;
      if ($count > 0) {
        $authored[$type] = $count;
      }
    }
    return [
      'workspaces' => $this->workspaces($uid),
      'tickets' => $this->openTickets($uid),
      'deleted_machines' => array_diff_key($machines, $disabled),
      'disabled_machines' => $disabled,
      'triggers' => $this->ownedBy('bb_ticket_trigger', 'actor_uid', $uid),
      'networks' => $this->ownedBy('bb_workspace', 'vpn_sync_account', $uid),
      'private_projects' => array_filter(
        $this->ownedBy('bb_project', 'owner_user_id', $uid),
        static fn ($project): bool => $project instanceof BbProjectInterface && $project->isPrivate(),
      ),
      'authored' => $authored,
    ];
  }

  /**
   * Deletes the account; what it wrote moves to the unknown user.
   *
   * The account is shut down first and its user row goes last, so a failure
   * midway leaves it blocked and retryable.
   *
   * @param \Drupal\user\UserInterface $user
   *   The account.
   * @param \Drupal\Core\Session\AccountInterface $actor
   *   Who deletes it; the caller has checked their right to.
   * @param (callable(\Drupal\user\UserInterface): mixed)|null $authorize
   *   A check of the current account under the lock; it throws to refuse.
   *
   * @throws \InvalidArgumentException
   *   When the account may not be deleted; nothing changed.
   * @throws \Drupal\bb_core\Account\AccountCleanupException
   *   When the removal fails partway; a retry is safe.
   * @throws \RuntimeException
   *   When another operation holds this account's lock; nothing changed.
   */
  public function delete(UserInterface $user, AccountInterface $actor, ?callable $authorize = NULL): void {
    $this->locked($user, function (UserInterface $user) use ($actor, $authorize): void {
      if ($authorize !== NULL) {
        $authorize($user);
      }
      $refusal = $this->refusal($user, $actor);
      if ($refusal !== NULL) {
        throw new \InvalidArgumentException((string) $refusal);
      }
      $busy = $this->busyMachines($user);
      if ($busy !== []) {
        throw new \InvalidArgumentException(sprintf('Its machine is in use: %s. A runner there is online or has an active run; stop it first.', self::labels($busy)));
      }
      $this->shutDown($user);
      try {
        $this->apply($user);
      }
      catch (\Throwable $error) {
        throw new AccountCleanupException('The account is blocked, but it could not be deleted completely. Retry delete.', 0, $error);
      }
    });
  }

  /**
   * Blocks the account, then ends its memberships, keys, tokens and sessions.
   *
   * Safe to repeat: a retry finds the account blocked and does the rest. Call
   * it inside locked().
   *
   * @throws \Drupal\bb_core\Account\AccountCleanupException
   *   When the cleanup fails partway; the account stays blocked.
   */
  public function shutDown(UserInterface $user): void {
    if (!$user->isBlocked()) {
      $user->block();
      // Core's signal for a trusted internal write; a service account's status
      // changes with it only.
      $user->setSyncing(TRUE);
      $user->save();
    }
    try {
      $uid = (int) $user->id();
      $memberships = $this->entityTypeManager->getStorage('og_membership');
      $memberships->delete($memberships->loadByProperties(['uid' => $uid]));
      foreach ($this->ownedBy('consumer', 'user_id', $uid) as $consumer) {
        // An API key goes; a client an operator set up stops acting as it.
        $consumer->hasField('bb_key_created') && !$consumer->get('bb_key_created')->isEmpty()
          ? $consumer->delete()
          : $consumer->set('user_id', NULL)->save();
      }
      foreach ($this->ownedBy('oauth2_token', 'auth_user_id', $uid) as $token) {
        $token->delete();
      }
      $this->userSessions->deleteAll($uid);
    }
    catch (\Throwable $error) {
      throw new AccountCleanupException('The account is blocked, but its memberships or keys could not be fully revoked. Retry.', 0, $error);
    }
  }

  /**
   * Runs an operation on the account as stored, alone.
   *
   * @param \Drupal\user\UserInterface $user
   *   The account.
   * @param callable(\Drupal\user\UserInterface): mixed $operation
   *   Gets the freshly loaded account.
   *
   * @return mixed
   *   What the operation returns.
   *
   * @throws \InvalidArgumentException
   *   When the account is gone, or the operation refuses.
   * @throws \RuntimeException
   *   When another operation holds this account's lock.
   */
  public function locked(UserInterface $user, callable $operation): mixed {
    $name = 'bb_core_account:' . $user->id();
    if (!$this->lock->acquire($name, 60.0)) {
      throw new \RuntimeException('Another operation on this account is in progress. Try again.');
    }
    try {
      $current = $this->entityTypeManager->getStorage('user')->loadUnchanged($user->id());
      if (!$current instanceof UserInterface) {
        throw new \InvalidArgumentException('The account no longer exists.');
      }
      return $operation($current);
    }
    finally {
      $this->lock->release($name);
    }
  }

  /**
   * Applies the effects and deletes the user; safe to repeat after a failure.
   */
  private function apply(UserInterface $user): void {
    $uid = (int) $user->id();
    $effects = $this->effects($user);
    $runners = array_keys($this->ownedBy('bb_conductor', 'owner_user_id', $uid));
    foreach ($effects['tickets'] as $ticket) {
      // The runner first: a ticket save refills an empty assignee from it.
      if (in_array((int) $ticket->get('conductor_id')->target_id, array_map('intval', $runners), TRUE)) {
        $ticket->set('conductor_id', NULL);
      }
      if ((int) $ticket->get('assignee_user_id')->target_id === $uid) {
        $ticket->set('assignee_user_id', NULL);
      }
      $ticket->get('reviewers')->filter(static fn ($item): bool => (int) $item->target_id !== $uid);
      $ticket->save();
    }
    $this->endThreads($uid);
    foreach ($effects['triggers'] as $trigger) {
      assert($trigger instanceof EntityPublishedInterface);
      $trigger->setUnpublished()->set('actor_uid', NULL)->save();
    }
    foreach ($effects['networks'] as $workspace) {
      // Empty, not the unknown user: the settings then ask for another one.
      // Syncing keeps `changed`, so a settings form open elsewhere still saves.
      $workspace->set('vpn_sync_account', NULL)->setSyncing(TRUE)->save();
    }
    array_map($this->machineGuard->disable(...), $effects['disabled_machines']);
    foreach ($effects['deleted_machines'] as $machine) {
      $machine->delete();
    }

    $transaction = $this->database->startTransaction();
    try {
      foreach (self::PERSONAL as $type => $field) {
        foreach ($this->ownedBy($type, $field, $uid) as $record) {
          $record->delete();
        }
      }
      $this->unknownUser->takeOver($uid);
      // UnknownUserHooks::userPredelete() admits only this signal.
      $user->setSyncing(TRUE);
      $user->delete();
    }
    catch (\Throwable $error) {
      $transaction->rollBack();
      throw $error;
    }
  }

  /**
   * Ends the account's threads; nobody else may.
   */
  private function endThreads(int $uid): void {
    foreach ($this->ownedBy('bb_thread', 'owner_user_id', $uid) as $thread) {
      $thread->set('state', 'ended')->save();
    }
  }

  /**
   * The workspaces the account is a member of.
   *
   * @return array<int|string, \Drupal\Core\Entity\ContentEntityInterface>
   *   Workspaces keyed by id.
   */
  private function workspaces(int $uid): array {
    $seats = array_filter(
      $this->ownedBy('og_membership', 'uid', $uid),
      static fn ($seat): bool => $seat->get('entity_type')->value === 'bb_workspace',
    );
    $ids = array_values(array_map(static fn ($seat) => $seat->get('entity_id')->value, $seats));
    /** @var array<int|string, \Drupal\Core\Entity\ContentEntityInterface> */
    return $this->entityTypeManager->getStorage('bb_workspace')->loadMultiple($ids);
  }

  /**
   * The machines the account owns.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbMachineInterface>
   *   Machines keyed by id.
   */
  private function machines(int $uid): array {
    /** @var array<int|string, \Drupal\bb_core\Entity\BbMachineInterface> */
    return $this->ownedBy('bb_machine', 'owner_user_id', $uid);
  }

  /**
   * The open tickets that name the account or one of its runners.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbTicketInterface>
   *   Tickets keyed by id.
   */
  private function openTickets(int $uid): array {
    $storage = $this->entityTypeManager->getStorage('bb_ticket');
    $query = $storage->getQuery()->accessCheck(FALSE);
    $names = $query->orConditionGroup()
      ->condition('assignee_user_id', $uid)
      ->condition('reviewers', $uid);
    $runners = array_keys($this->ownedBy('bb_conductor', 'owner_user_id', $uid));
    if ($runners !== []) {
      $names->condition('conductor_id', $runners, 'IN');
    }
    ConductorDeactivationReassigner::addNonTerminalCondition($query->condition($names));
    /** @var array<int|string, \Drupal\bb_core\Entity\BbTicketInterface> */
    return $storage->loadMultiple($query->execute());
  }

  /**
   * The entities of an optional type whose field names the account.
   *
   * @return array<int|string, \Drupal\Core\Entity\ContentEntityInterface>
   *   Entities keyed by id.
   */
  private function ownedBy(string $type, string $field, int $uid): array {
    if (!$this->entityTypeManager->hasDefinition($type)) {
      return [];
    }
    /** @var array<int|string, \Drupal\Core\Entity\ContentEntityInterface> */
    return $this->entityTypeManager->getStorage($type)->loadByProperties([$field => $uid]);
  }

  /**
   * The labels, joined for a sentence.
   *
   * @param array<int|string, \Drupal\Core\Entity\EntityInterface> $entities
   *   The entities.
   */
  private static function labels(array $entities): string {
    return implode(', ', array_map(static fn ($entity): string => (string) $entity->label(), $entities));
  }

}
