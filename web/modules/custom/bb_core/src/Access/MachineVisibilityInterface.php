<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachineInterface;

/**
 * Who may see a machine, and which machines an account may see.
 *
 * Per-machine grants only: the owner, and for a bot-owned machine the
 * developers of the bot's teams and the admins of its workspace. Site-wide
 * grants (admin, `view bb_machine` held as a Drupal role) stay with the access
 * handlers and are not listed. viewerIds() is the entry point for anything that
 * grants reach to a machine, such as the private-network policy sync and
 * `bakers ssh`.
 */
interface MachineVisibilityInterface {

  /**
   * The user ids that may see and reach a machine, ascending.
   *
   * An admin of a bot's workspace without a developer seat only sees the
   * machine, so they are not listed here.
   *
   * @return list<int>
   *   The owner and, for a bot owner, the developers of its teams.
   */
  public function viewerIds(BbMachineInterface $machine): array;

  /**
   * The machine ids an account may see, ascending.
   *
   * @return list<int>
   *   Its own machines, those of the bots in the teams it develops in and
   *   those of the bots it administers.
   */
  public function machineIds(AccountInterface $account): array;

  /**
   * The machines of the service accounts with an active seat in a team.
   *
   * Grants nothing: it says which machines belong to a team's list, not who
   * may see them. Pair it with machineIds() or the query access.
   *
   * @return list<int>
   *   The machine ids, ascending.
   */
  public function teamMachineIds(int $team_id): array;

  /**
   * The machine ids the private-network policy sync of an account gets.
   *
   * For that sync alone: it grants no view of a machine. Unlike machineIds(),
   * a bot's team seats count here as a developer's do. Only a bot gets other
   * people's machines: the answer carries the waiting login of each, and
   * whoever has that could register the machine as their own.
   *
   * @return list<int>
   *   Of the machines that may join the network, its own and those of the bots,
   *   for a bot of everyone, in the teams where it has a developer's rights,
   *   ascending.
   */
  public function syncMachineIds(AccountInterface $account): array;

  /**
   * Whether a machine may join the private network of its workspace.
   *
   * A bot's machine always may, a person's once its owner opted in.
   */
  public function mayJoinNetwork(BbMachineInterface $machine): bool;

  /**
   * Whether an account is an admin of the service account that owns an entry.
   *
   * It holds the Admin rank in the bot's workspace and is not the bot itself;
   * never true for a person's runner or machine.
   */
  public function isAdminOf(BbConductorInterface|BbMachineInterface $entry, AccountInterface $account): bool;

  /**
   * Whether an account may set the local user SSH signs in as on a machine.
   *
   * On a person's machine its owner alone; on a bot's machine isAdminOf().
   * Instance admins get no exception.
   */
  public function maySetSshUser(BbMachineInterface $machine, AccountInterface $account): bool;

  /**
   * Whether an account may see a machine.
   */
  public function canView(BbMachineInterface $machine, AccountInterface $account): bool;

  /**
   * Forgets every memo; a membership change can move any account's answer.
   */
  public function reset(): void;

}
