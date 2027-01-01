<?php

declare(strict_types=1);

namespace Drupal\bb_oauth_device\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Drupal\bb_oauth_device\Access\DeviceAccess;
use Symfony\Component\Routing\RouteCollection;

/**
 * Gives the Views-owned device list its owner-only access and description.
 */
final class DeviceRouteSubscriber extends RouteSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    $list = $collection->get('view.bb_devices.page');
    if ($list === NULL) {
      return;
    }
    $list->setDefault('_description', 'The devices you confirmed; each acts as you until you sign it out.');
    $list->setOption('parameters', ['user' => ['type' => 'entity:user']] + ($list->getOption('parameters') ?? []));
    $list->setOption('_bb_user_area', TRUE);
    $list->setRequirement('_custom_access', DeviceAccess::class . '::personal');
    $list->setRequirement('user', '\d+');
    // A device's own token must not list or sign out devices.
    $list->setOption('_auth', ['cookie']);
    // A device leaves the list when its token expires, which clears no cache.
    $list->setOption('no_cache', TRUE);
  }

}
