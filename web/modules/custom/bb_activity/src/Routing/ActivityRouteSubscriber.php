<?php

declare(strict_types=1);

namespace Drupal\bb_activity\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Symfony\Component\Routing\RouteCollection;

/**
 * Describes the Activities tabs and gates the machine's like its Overview.
 *
 * Views owns the routes. BbWorkspaceRouteSubscriber gates the tabs below a
 * workspace; the machine's lies in the user area, so its checks are set here.
 */
final class ActivityRouteSubscriber extends RouteSubscriberBase {

  /**
   * The line under the page title, by route.
   */
  private const DESCRIPTIONS = [
    'view.activities.project_page' => "The activities of this project's tickets.",
    'view.activities.team_page' => "The activities of the tickets of this team's projects.",
    'view.activities.group_page' => "The activities of the tickets of this group's projects.",
    'view.activities.machine_page' => 'The activities of the runs on this machine.',
    'view.activities.conductor_page' => "The activities of this runner's runs.",
  ];

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    foreach (self::DESCRIPTIONS as $name => $description) {
      $collection->get($name)?->setDefault('_description', $description);
    }
    $machine = $collection->get('view.activities.machine_page');
    if ($machine === NULL) {
      return;
    }
    $parameters = $machine->getOption('parameters') ?? [];
    $parameters['user'] = ['type' => 'entity:user'];
    $parameters['bb_machine'] = ['type' => 'entity:bb_machine'];
    $machine->setOption('parameters', $parameters);
    $machine->setOption('_bb_user_area', TRUE);
    // Entity access first: its 403 wins over the owner check's 404.
    $machine->setRequirements([
      '_entity_access' => 'bb_machine.view',
      '_bb_machine_owner_match' => 'TRUE',
      'user' => '\d+',
    ] + $machine->getRequirements());
  }

}
