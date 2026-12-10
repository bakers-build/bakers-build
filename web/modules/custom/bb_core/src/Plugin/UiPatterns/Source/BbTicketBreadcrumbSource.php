<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\bb_core\Controller\BbTicketDetailController;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;

/**
 * Project, its Tickets list and the ticket's identifier on the ticket page.
 */
#[Source(
  id: 'bb_ticket_breadcrumb',
  label: new TranslatableMarkup('[bakers.build] Ticket breadcrumb'),
  description: new TranslatableMarkup('Project, Tickets and the current ticket crumbs on the ticket page.'),
  prop_types: ['slot'],
)]
final class BbTicketBreadcrumbSource extends SourcePluginBase {

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    $build = ['#cache' => ['contexts' => ['url.path', 'route']]];
    $ticket = $this->routeMatch->getParameter('bb_ticket');
    if (!in_array($this->routeMatch->getRouteName(), BbTicketDetailController::PAGE_ROUTES, TRUE) || !$ticket instanceof BbTicketInterface) {
      return $build;
    }
    $cache = CacheableMetadata::createFromRenderArray($build)->addCacheableDependency($ticket);
    $items = [];
    $project = $ticket->getProject();
    if ($project !== NULL) {
      $cache->addCacheableDependency($project);
      $project_url = $project->toUrl();
      $items[] = $project_url->access()
        ? ['label' => (string) $project->label(), 'url' => $project_url->toString()]
        : ['label' => (string) $project->label()];
      // The list checks its own access, as the rail's Tickets entry does.
      $parameters = ['bb_project' => $project->id()];
      $workspace = $this->routeMatch->getParameter('bb_workspace');
      if ($workspace instanceof BbWorkspaceInterface) {
        $parameters['bb_workspace'] = $workspace->getSlug();
      }
      $items[] = [
        'label' => (string) $this->t('Tickets'),
        'url' => Url::fromRoute('view.tickets.project_tickets', $parameters)->toString(),
      ];
    }
    $items[] = $ticket->getIdentifier() !== ''
      ? ['label' => $ticket->getIdentifier(), 'mono' => TRUE]
      : ['label' => (string) $ticket->label()];
    $build += [
      '#type' => 'component',
      '#component' => 'bb_theme:breadcrumb',
      '#props' => ['label' => (string) $this->t('Breadcrumb'), 'items' => $items],
    ];
    $cache->addCacheContexts(['user'])->applyTo($build);
    return $build;
  }

}
