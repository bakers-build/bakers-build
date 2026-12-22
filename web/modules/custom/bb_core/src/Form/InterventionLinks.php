<?php

declare(strict_types=1);

namespace Drupal\bb_core\Form;

use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * Addresses of the ticket intervention dialog, and how htmx opens them.
 *
 * BbTicketActionForm answers them; the query says what it asks.
 */
final class InterventionLinks {

  /**
   * The query key that names the run a confirmation is about.
   */
  public const string RUN_PARAMETER = 'run';

  /**
   * The query key that names the action a failed run's confirmation is for.
   */
  public const string RUN_ACTION_PARAMETER = 'run_action';

  /**
   * The query key that names the freeze target (`1` freeze, `0` unfreeze).
   */
  public const string FREEZE_PARAMETER = 'frozen';

  /**
   * The confirmation address for cancelling the ticket or one of its runs.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket the confirmation belongs to.
   * @param \Drupal\bb_core\Entity\BbRunInterface|null $run
   *   The run to cancel, or NULL to cancel the ticket.
   * @param bool $dialog
   *   TRUE for the dialog wrapper format, FALSE for the plain page.
   */
  public static function confirmationUrl(BbTicketInterface $ticket, ?BbRunInterface $run, bool $dialog): Url {
    $query = ['destination' => $ticket->toUrl()->toString()];
    if ($run !== NULL) {
      $query[self::RUN_PARAMETER] = $run->uuid();
    }
    if ($dialog) {
      $query['_wrapper_format'] = 'island_dialog';
    }
    return Url::fromRoute('entity.bb_ticket.action_form', $ticket->toUrl()->getRouteParameters(), ['query' => $query]);
  }

  /**
   * The confirmation address for freezing or unfreezing the ticket.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket the confirmation belongs to.
   * @param bool $frozen
   *   TRUE to freeze, FALSE to unfreeze.
   * @param bool $dialog
   *   TRUE for the dialog wrapper format, FALSE for the plain page.
   */
  public static function freezeUrl(BbTicketInterface $ticket, bool $frozen, bool $dialog): Url {
    $query = [
      'destination' => $ticket->toUrl()->toString(),
      self::FREEZE_PARAMETER => $frozen ? '1' : '0',
    ];
    if ($dialog) {
      $query['_wrapper_format'] = 'island_dialog';
    }
    return Url::fromRoute('entity.bb_ticket.action_form', $ticket->toUrl()->getRouteParameters(), ['query' => $query]);
  }

  /**
   * The htmx attributes that open a confirmation in the shell's overlay.
   *
   * The same contract a create trigger uses: the overlay container is the
   * target and only the `dialog` element of the answer is swapped in.
   *
   * @return array<string, string>
   *   The `hx` keys of an action cell or button.
   */
  public static function dialogHx(BbTicketInterface $ticket, ?BbRunInterface $run): array {
    return self::overlayHx(self::confirmationUrl($ticket, $run, TRUE));
  }

  /**
   * The confirmation address for retrying or re-dispatching a failed run.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket the confirmation belongs to.
   * @param \Drupal\bb_core\Entity\BbRunInterface $run
   *   The failed run.
   * @param string $action
   *   RunInterventions::RETRY or RunInterventions::REDISPATCH.
   * @param bool $dialog
   *   TRUE for the dialog wrapper format, FALSE for the plain page.
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  public static function runActionUrl(BbTicketInterface $ticket, BbRunInterface $run, string $action, bool $dialog): Url {
    $url = self::confirmationUrl($ticket, $run, $dialog);
    $url->setOption('query', $url->getOption('query') + [self::RUN_ACTION_PARAMETER => $action]);
    return $url;
  }

  /**
   * The htmx attributes that open a run action's confirmation in the overlay.
   *
   * @return array<string, string>
   *   The `hx` keys of an action cell or button.
   */
  public static function runActionHx(BbTicketInterface $ticket, BbRunInterface $run, string $action): array {
    return self::overlayHx(self::runActionUrl($ticket, $run, $action, TRUE));
  }

  /**
   * The htmx attributes that load an address into the overlay.
   *
   * @return array<string, string>
   *   The `hx` keys.
   */
  private static function overlayHx(Url $url): array {
    return [
      'get' => $url->toString(),
      'target' => '#bakers-overlay',
      'select' => 'dialog',
      'swap' => 'innerHTML',
    ];
  }

}
