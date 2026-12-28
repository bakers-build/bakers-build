<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\views\Entity\View;
use Symfony\Component\Yaml\Yaml;

/**
 * Supplies the machines view's routes to navigation tests.
 *
 * Mirrors `RunsNavigationViewsTrait`: a stub `View` with the shipped id, page
 * paths and permission, so the routes resolve without the machine query.
 */
trait MachinesNavigationViewsTrait {

  /**
   * Registers the machine list routes from the shipped page displays' paths.
   */
  protected function installMachinesNavigationViews(): void {
    $shipped = Yaml::parseFile(dirname(DRUPAL_ROOT) . '/recipes/bakers/config/views.view.machines.yml')['display'];
    $displays = [
      'default' => [
        'id' => 'default',
        'display_title' => 'Default',
        'display_plugin' => 'default',
        'position' => 0,
        'display_options' => ['access' => $shipped['default']['display_options']['access']],
      ],
    ];
    foreach (['user_list', 'team_machines'] as $id) {
      $displays[$id] = [
        'id' => $id,
        'display_title' => $shipped[$id]['display_title'],
        'display_plugin' => 'page',
        'position' => $shipped[$id]['position'],
        'display_options' => ['path' => $shipped[$id]['display_options']['path']],
      ];
    }
    View::create([
      'id' => 'machines',
      'label' => 'Machine navigation routes',
      'base_table' => 'users_field_data',
      'base_field' => 'uid',
      'display' => $displays,
    ])->save();
  }

}
