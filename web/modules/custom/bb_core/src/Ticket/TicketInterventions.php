<?php

declare(strict_types=1);

namespace Drupal\bb_core\Ticket;

use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * Who may freeze, unfreeze or cancel a ticket.
 *
 * AI agents drive the workflow; a human on the ticket detail intervenes, each
 * time through a confirmation. Settings carry no transition; Delete is their
 * one action. The rules on a ticket's runs live in RunInterventions.
 */
final class TicketInterventions {

  /**
   * The one ticket transition the detail page offers.
   */
  public const string CANCEL = 'cancel';

  /**
   * Whether the current account may write the ticket's workflow state.
   */
  public static function maySetState(BbTicketInterface $ticket): bool {
    return !$ticket->get('state')->isEmpty()
      && $ticket->access('update')
      && $ticket->get('state')->access('edit');
  }

  /**
   * Whether the current account may cancel the ticket now.
   */
  public static function mayCancelTicket(BbTicketInterface $ticket): bool {
    return self::maySetState($ticket) && $ticket->getState()->isTransitionAllowed(self::CANCEL);
  }

  /**
   * Whether the current account may write the ticket's frozen flag.
   */
  private static function maySetFrozen(BbTicketInterface $ticket): bool {
    return $ticket->access('update') && $ticket->get('frozen')->access('edit');
  }

  /**
   * Whether the current account may freeze the ticket now.
   */
  public static function mayFreeze(BbTicketInterface $ticket): bool {
    return self::maySetFrozen($ticket) && !$ticket->isFrozen();
  }

  /**
   * Whether the current account may unfreeze the ticket now.
   */
  public static function mayUnfreeze(BbTicketInterface $ticket): bool {
    return self::maySetFrozen($ticket) && $ticket->isFrozen();
  }

}
