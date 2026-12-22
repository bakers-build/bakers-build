<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\views\field;

use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Form\InterventionLinks;
use Drupal\bb_core\Form\OverlayTrigger;
use Drupal\bb_core\Run\RunInterventions;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\EntityLink;
use Drupal\views\ResultRow;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Cancel run on an active run the reader may cancel, otherwise Open run.
 *
 * Cancel opens its confirmation in the shell dialog; the plain `href` is the
 * full-page confirmation for a browser without JavaScript.
 */
#[ViewsField('bb_run_action')]
final class BbRunAction extends EntityLink {

  /**
   * Says whether the reader may cancel the run.
   */
  protected RunInterventions $interventions;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->interventions = $container->get('bb_core.run_interventions');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function getUrlInfo(ResultRow $row) {
    $run = $this->getEntity($row);
    $ticket = $run instanceof BbRunInterface ? $run->getTicket() : NULL;
    if ($ticket !== NULL && $this->interventions->allowed(RunInterventions::CANCEL, $run)) {
      $url = InterventionLinks::confirmationUrl($ticket, $run, FALSE);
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
