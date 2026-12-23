<?php

declare(strict_types=1);

namespace Drupal\bb_api_key;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_core\Account\UnknownUser;
use Drupal\bb_core\Conductor\ConductorDeactivationReassigner;
use Drupal\bb_core\Conductor\MachineRemovalGuard;
use Drupal\user\UserInterface;

/**
 * What goes with a deleted service account, and the removal itself.
 *
 * `ServiceAccountManager::delete()` authorizes and shuts the account down
 * first; the confirmation form reads the same effects.
 */
final class ServiceAccountDeletion {

  /**
   * Content whose author becomes the unknown user, as the form counts it.
   */
  private const array AUTHORED = ['bb_ticket', 'bb_comment', 'bb_run', 'bb_track_worklog'];

  /**
   * The account's own settings, deleted with it.
   */
  private const array PERSONAL = ['bb_profile' => 'uid', 'bb_notification_setting' => 'user_id'];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly MachineRemovalGuard $machineGuard,
    private readonly UnknownUser $unknownUser,
  ) {}

  /**
   * What deleting the account changes elsewhere.
   *
   * @return array{busy: array<int|string, \Drupal\bb_core\Entity\BbMachineInterface>, tickets: array<int|string, \Drupal\bb_core\Entity\BbTicketInterface>, deleted_machines: array<int|string, \Drupal\bb_core\Entity\BbMachineInterface>, disabled_machines: array<int|string, \Drupal\bb_core\Entity\BbMachineInterface>, triggers: array<int|string, \Drupal\Core\Entity\ContentEntityInterface>, authored: array<string, int>}
   *   `busy` machines refuse the delete; `tickets` are the open ones it is
   *   assignee, reviewer or runner owner of; `authored` counts per type.
   */
  public function effects(UserInterface $user): array {
    $uid = (int) $user->id();
    /** @var array<int|string, \Drupal\bb_core\Entity\BbMachineInterface> $machines */
    $machines = $this->ownedBy('bb_machine', 'owner_user_id', $uid);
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
      'busy' => array_filter($machines, fn ($machine): bool => $this->machineGuard->blockers($machine) !== []),
      'tickets' => $this->openTickets($uid),
      'deleted_machines' => array_diff_key($machines, $disabled),
      'disabled_machines' => $disabled,
      'triggers' => $this->ownedBy('bb_ticket_trigger', 'actor_uid', $uid),
      'authored' => $authored,
    ];
  }

  /**
   * Refuses while a machine of the account is in use.
   *
   * @throws \InvalidArgumentException
   *   Naming the machines.
   */
  public function assertIdle(UserInterface $user): void {
    $busy = array_map(static fn ($machine): string => (string) $machine->label(), $this->effects($user)['busy']);
    if ($busy !== []) {
      throw new \InvalidArgumentException(sprintf('Its machine is in use: %s. A runner there is online or has an active run; stop it first.', implode(', ', $busy)));
    }
  }

  /**
   * Applies the effects and deletes the user; safe to repeat after a failure.
   */
  public function apply(UserInterface $user): void {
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
    foreach ($effects['triggers'] as $trigger) {
      $trigger->set('enabled', FALSE)->set('actor_uid', NULL)->save();
    }
    array_map($this->machineGuard->disable(...), $effects['disabled_machines']);
    foreach ($effects['deleted_machines'] as $machine) {
      $machine->delete();
    }

    $transaction = $this->database->startTransaction();
    try {
      foreach (self::PERSONAL as $type => $field) {
        foreach ($this->ownedBy($type, $field, $uid) as $setting) {
          $setting->delete();
        }
      }
      $this->unknownUser->takeOver($uid);
      // ServiceAccountHooks::userPredelete() admits only this signal.
      $user->setSyncing(TRUE);
      $user->delete();
    }
    catch (\Throwable $error) {
      $transaction->rollBack();
      throw $error;
    }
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

}
