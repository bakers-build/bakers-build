<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\views\field;

use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Form\OverlayTrigger;
use Drupal\bb_core\Ticket\TicketInterventions;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\EntityLink;
use Drupal\views\ResultRow;

/**
 * Cancel run on an active run the reader may cancel, otherwise Open run.
 *
 * Cancel opens its confirmation in the shell dialog; the plain `href` is the
 * full-page confirmation for a browser without JavaScript.
 */
#[ViewsField('bb_run_action')]
final class BbRunAction extends EntityLink {

  /**
   * {@inheritdoc}
   */
  protected function getUrlInfo(ResultRow $row) {
    $run = $this->getEntity($row);
    $ticket = $run instanceof BbRunInterface ? $run->getTicket() : NULL;
    if ($ticket !== NULL && TicketInterventions::mayCancelActiveRun($run, $ticket)) {
      $url = TicketInterventions::confirmationUrl($ticket, $run, FALSE);
      return $url->setOption('attributes', OverlayTrigger::attributes($url));
    }
    return parent::getUrlInfo($row);
  }

  /**
   * {@inheritdoc}
   */
  protected function renderLink(ResultRow $row) {
    parent::renderLink($row);
    $cancel = $this->options['alter']['url']?->getRouteName() === 'entity.bb_ticket.action_form';
    return (string) ($cancel ? $this->t('Cancel run') : $this->t('Open run'));
  }

}
