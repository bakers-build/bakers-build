<?php

declare(strict_types=1);

namespace Drupal\bb_core\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Drupal\bb_core\Form\PersonDeleteForm;
use Symfony\Component\Routing\RouteCollection;

/**
 * Shows the delete confirmation on core's page to cancel an account.
 *
 * Core's own `user.delete` access check stays.
 */
final class PersonDeleteRouteSubscriber extends RouteSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    $route = $collection->get('entity.user.cancel_form');
    if ($route !== NULL) {
      $defaults = array_diff_key($route->getDefaults(), ['_entity_form' => TRUE]);
      $route->setDefaults(['_form' => PersonDeleteForm::class, '_title' => 'Delete account'] + $defaults);
    }
  }

}
