<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\views\Entity\View;
use Symfony\Component\Yaml\Yaml;

/**
 * Supplies the team Projects tab route to navigation tests.
 *
 * Mirrors `RunsNavigationViewsTrait`: a stub `View` with the shipped id and
 * page path, so the local task resolves without the project query.
 */
trait ProjectsNavigationViewsTrait {

  /**
   * Registers the Projects tab route from the shipped page display's path.
   */
  protected function installProjectsTabRoute(): void {
    $shipped = Yaml::parseFile(dirname(DRUPAL_ROOT) . '/recipes/bakers/config/views.view.projects.yml');
    View::create([
      'id' => 'projects',
      'label' => 'Projects tab route',
      'base_table' => 'users_field_data',
      'base_field' => 'uid',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_title' => 'Default',
          'display_plugin' => 'default',
          'position' => 0,
          'display_options' => ['access' => ['type' => 'none']],
        ],
        'team_projects_page' => [
          'id' => 'team_projects_page',
          'display_title' => 'Team projects',
          'display_plugin' => 'page',
          'position' => 1,
          'display_options' => [
            'path' => $shipped['display']['team_projects_page']['display_options']['path'],
          ],
        ],
      ],
    ])->save();
  }

}
