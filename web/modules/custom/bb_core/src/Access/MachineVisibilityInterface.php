<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Entity\BbMachineInterface;

/**
 * Who may see a machine, and which machines an account may see.
 *
 * Per-machine grants only: the owner, and for a bot-owned machine the
 * developers of the bot's teams. Site-wide grants (admin, `view bb_machine`
 * held as a Drupal role) stay with the access handlers and are not listed.
 * The entry point for anything that grants reach to a machine, such as the
 * private-network policy sync and `bakers ssh`.
 */
interface MachineVisibilityInterface {

  /**
   * The user ids that may see a machine, ascending.
   *
   * @return list<int>
   *   The owner and, for a bot owner, the developers of its teams.
   */
  public function viewerIds(BbMachineInterface $machine): array;

  /**
   * The machine ids an account may see, ascending.
   *
   * @return list<int>
   *   Its own machines and those of the bots in the teams it develops in.
   */
  public function machineIds(AccountInterface $account): array;

  /**
   * Whether an account may see a machine.
   */
  public function canView(BbMachineInterface $machine, AccountInterface $account): bool;

  /**
   * Forgets every memo; a membership change can move any account's answer.
   */
  public function reset(): void;

}
