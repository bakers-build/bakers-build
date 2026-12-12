<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\views\area;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\views\Attribute\ViewsArea;
use Drupal\views\Plugin\views\area\AreaPluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The "Show in list →" link: the project's tickets under the argument ticket.
 *
 * `closed=all` keeps the closed ones in. Rendered only beside results, so
 * the link never opens an empty list.
 */
#[ViewsArea('bb_sub_tickets_link')]
final class BbSubTicketsLink extends AreaPluginBase {

  /**
   * Loads the argument ticket.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  public function render($empty = FALSE) {
    if ($empty) {
      return [];
    }
    $ticket = $this->view->argument['parent_id']->argument ?? NULL;
    $ticket = $ticket === NULL ? NULL : $this->entityTypeManager->getStorage('bb_ticket')->load($ticket);
    return $ticket instanceof BbTicketInterface ? self::link($ticket) : [];
  }

  /**
   * The link for a ticket, also below the sub-tickets in its main area.
   *
   * @return array<string, mixed>
   *   A plain `list` with the one link, or nothing without project or key.
   */
  public static function link(BbTicketInterface $ticket): array {
    if ($ticket->getProjectId() === NULL || $ticket->getIdentifier() === '') {
      return [];
    }
    $url = Url::fromRoute(
      'view.tickets.project_tickets',
      ['bb_project' => $ticket->getProjectId()],
      ['query' => ['parent' => $ticket->getIdentifier(), 'closed' => 'all']],
    )->toString();
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:list',
      '#props' => [
        'layout' => 'plain',
        'items' => [
          [
            'cells' => [
              'value' => ['kind' => 'link', 'value' => (string) new TranslatableMarkup('Show in list →'), 'url' => $url],
            ],
          ],
        ],
      ],
      '#cache' => ['tags' => $ticket->getCacheTags()],
    ];
  }

}
