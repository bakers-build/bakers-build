<?php

declare(strict_types=1);

namespace Drupal\bb_core\Routing;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\entity\Routing\AdminHtmlRouteProvider;
use Drupal\bb_core\Controller\BbTicketDetailController;
use Symfony\Component\Routing\Route;

/**
 * Uses the full Display Builder view for the canonical ticket screen.
 *
 * Edit (the `settings` operation) and delete render in the app shell.
 *
 * @see \Drupal\bb_core\Routing\BbTeamRouteProvider
 */
final class BbTicketRouteProvider extends AdminHtmlRouteProvider {

  /**
   * The line under the page title, by route.
   */
  private const DESCRIPTIONS = [
    'entity.bb_ticket.add_form' => 'Add a ticket to a project of this workspace.',
  ];

  /**
   * {@inheritdoc}
   */
  public function getRoutes(EntityTypeInterface $entity_type) {
    $collection = parent::getRoutes($entity_type);
    foreach (self::DESCRIPTIONS as $name => $description) {
      $collection->get($name)?->setDefault('_description', $description);
    }
    $edit = $collection->get('entity.bb_ticket.edit_form');
    if ($edit !== NULL) {
      // The in-place editor: the edit form's access, the `inline` form mode.
      $inline = clone $edit;
      $inline->setPath($edit->getPath() . '/inline');
      $inline->setDefault('_entity_form', 'bb_ticket.inline');
      $collection->add('entity.bb_ticket.inline_form', $inline);
    }
    return $collection;
  }

  /**
   * {@inheritdoc}
   */
  protected function getCanonicalRoute(EntityTypeInterface $entity_type): ?Route {
    $route = parent::getCanonicalRoute($entity_type);
    if ($route === NULL) {
      return NULL;
    }
    $defaults = $route->getDefaults();
    $defaults['_entity_view'] = 'bb_ticket.full';
    unset($defaults['_controller']);
    $defaults['_title_callback'] = BbTicketDetailController::class . '::title';
    unset($defaults['_title'], $defaults['_title_callback_arguments']);
    $route->setDefaults($defaults);
    return $route;
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditFormRoute(EntityTypeInterface $entity_type): ?Route {
    $route = parent::getEditFormRoute($entity_type);
    if ($route !== NULL) {
      $route->setDefault('_entity_form', 'bb_ticket.settings');
      // The shell's page header keeps the ticket headline on its Settings.
      $route->setDefault('_title_callback', BbTicketDetailController::class . '::title');
    }
    return $route;
  }

}
