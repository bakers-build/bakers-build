<?php

declare(strict_types=1);

namespace Drupal\bb_core\Ticket;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountSwitcherInterface;

/**
 * Freezes, unfreezes and cancels tickets, and says who may.
 *
 * AI agents drive the workflow; a human on the ticket detail intervenes, each
 * time through a confirmation. Settings carry no transition; Delete is their
 * one action. The rules on a ticket's runs live in RunInterventions.
 *
 * Every write reloads the ticket and checks it for the acting account first:
 * a refusal is an \InvalidArgumentException and changes nothing. The may…()
 * questions are for rendering and answer for the current user.
 */
final class TicketInterventions {

  /**
   * The one ticket transition the detail page offers.
   */
  public const string CANCEL = 'cancel';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountSwitcherInterface $accountSwitcher,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * Freezes or unfreezes the ticket; one already so stays so.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param bool $frozen
   *   Whether it is frozen afterwards.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   Whose rights decide, whoever is logged in.
   *
   * @return \Drupal\bb_core\Entity\BbTicketInterface
   *   The saved ticket.
   *
   * @throws \InvalidArgumentException
   */
  public function setFrozen(BbTicketInterface $ticket, bool $frozen, AccountInterface $as): BbTicketInterface {
    return $this->change(
      $ticket,
      $as,
      static fn (BbTicketInterface $stored): bool => self::maySetFrozen($stored, $as),
      static fn (BbTicketInterface $stored) => $stored->setFrozen($frozen),
    );
  }

  /**
   * Cancels the ticket when it is still in the given state.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param string $fromState
   *   The state the account saw when it decided.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   Whose rights decide, whoever is logged in.
   *
   * @return \Drupal\bb_core\Entity\BbTicketInterface
   *   The saved ticket.
   *
   * @throws \InvalidArgumentException
   */
  public function cancel(BbTicketInterface $ticket, string $fromState, AccountInterface $as): BbTicketInterface {
    return $this->change(
      $ticket,
      $as,
      static fn (BbTicketInterface $stored): bool => self::mayCancel($stored, $as) && $stored->getState()->getId() === $fromState,
      static fn (BbTicketInterface $stored) => $stored->getState()->applyTransitionById(self::CANCEL),
    );
  }

  /**
   * Whether the current user may cancel the ticket now.
   */
  public function mayCancelTicket(BbTicketInterface $ticket): bool {
    return self::mayCancel($ticket, $this->currentUser);
  }

  /**
   * Whether the current user may freeze the ticket now.
   */
  public function mayFreeze(BbTicketInterface $ticket): bool {
    return !$ticket->isFrozen() && self::maySetFrozen($ticket, $this->currentUser);
  }

  /**
   * Whether the current user may unfreeze the ticket now.
   */
  public function mayUnfreeze(BbTicketInterface $ticket): bool {
    return $ticket->isFrozen() && self::maySetFrozen($ticket, $this->currentUser);
  }

  /**
   * Reloads, checks, tries on a copy, then changes and saves the ticket.
   *
   * Runs as the account: the note on an ended run and some constraints read
   * the current user.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   The acting account.
   * @param callable(\Drupal\bb_core\Entity\BbTicketInterface): bool $may
   *   Whether the stored ticket may be changed.
   * @param callable(\Drupal\bb_core\Entity\BbTicketInterface): mixed $change
   *   Changes the ticket it gets.
   *
   * @return \Drupal\bb_core\Entity\BbTicketInterface
   *   The saved ticket.
   *
   * @throws \InvalidArgumentException
   */
  private function change(BbTicketInterface $ticket, AccountInterface $as, callable $may, callable $change): BbTicketInterface {
    $this->accountSwitcher->switchTo($as);
    try {
      $stored = $this->entityTypeManager->getStorage('bb_ticket')->loadUnchanged((int) $ticket->id());
      if (!$stored instanceof BbTicketInterface || !$may($stored)) {
        throw new \InvalidArgumentException('You may not change the ticket this way now.');
      }
      $copy = clone $stored;
      $change($copy);
      TicketWriter::assertValid($copy);
      $change($stored);
      $stored->save();
      return $stored;
    }
    finally {
      $this->accountSwitcher->switchBack();
    }
  }

  /**
   * Whether the account may cancel the ticket now.
   */
  private static function mayCancel(BbTicketInterface $ticket, AccountInterface $as): bool {
    return !$ticket->get('state')->isEmpty()
      && $ticket->access('update', $as)
      && $ticket->get('state')->access('edit', $as)
      && $ticket->getState()->isTransitionAllowed(self::CANCEL);
  }

  /**
   * Whether the account may write the ticket's frozen flag.
   */
  private static function maySetFrozen(BbTicketInterface $ticket, AccountInterface $as): bool {
    return $ticket->access('update', $as) && $ticket->get('frozen')->access('edit', $as);
  }

}
