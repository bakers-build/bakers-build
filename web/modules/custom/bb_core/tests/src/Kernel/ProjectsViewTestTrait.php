<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\bb_core\Access\WorkspaceResolverInterface;
use Drupal\bb_core\Entity\BbMachine;
use Drupal\views\Views;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Route;
use Symfony\Component\Yaml\Yaml;

/**
 * Installs and executes the projects screen's two shipped views.
 *
 * Three classes assert different properties of the same two views — tenancy,
 * ambient scoping, and the rendered table — and each needs the same two
 * mechanics: get the view into the test environment, and run it with a given
 * argument. They live here rather than being copied, so a change to how the
 * views are reached changes one place.
 */
trait ProjectsViewTestTrait {

  /**
   * Makes one of the projects screen's shipped views exist in this environment.
   *
   * THE FILE ON DISK IS THE SOURCE — a rotted file fails here rather than
   * passing against a copy restated in a test — and the only assertion made is
   * that the file exists and parses. Whether an install path would have
   * delivered it is a different property, asserted by the recipe run rather
   * than guessed at here.
   *
   * Both views compose display_builder sources and ship from the recipe.
   * Their schema belongs to display_builder_views, which bb_core does not
   * depend on. Keeping these views outside module config avoids optional
   * installation before that schema is available. Callers must enable
   * display_builder_views before saving either view.
   *
   * @param string $name
   *   The config object name, e.g. `views.view.projects`.
   */
  protected function installShippedView(string $name): void {
    $candidates = [
      // The repository root, from this file's own location — the module
      // extension list answers a path relative to the APP root (`web/`), which
      // cannot reach `recipes/` above it.
      dirname(__DIR__, 7) . '/recipes/bakers/config/' . $name . '.yml',
      $this->container->get('extension.list.module')->getPath('bb_core')
        . '/config/optional/' . $name . '.yml',
    ];
    $path = NULL;
    foreach ($candidates as $candidate) {
      if (file_exists($candidate)) {
        $path = $candidate;
        break;
      }
    }
    self::assertNotNull(
      $path,
      "$name is shipped in neither recipes/bakers/config nor bb_core/config/optional.",
    );
    $data = Yaml::parseFile($path);
    self::assertIsArray($data, "$name did not parse as a YAML mapping.");
    self::assertArrayHasKey('id', $data, "$name carries no view id.");

    // A listing renders its rows in the row view modes its displays name; a
    // Search API view declares no dependency on them, so they are read from
    // the row options. Those displays need Display Builder's entity view
    // schema, so a test that does not enable it does not render rows either.
    if ($this->container->get('module_handler')->moduleExists('display_builder_entity_view')) {
      foreach ($data['display'] ?? [] as $display) {
        $row = $display['display_options']['row'] ?? [];
        foreach ($row['options']['view_modes'] ?? [] as $datasource => $modes) {
          foreach ($modes as $view_mode) {
            $this->installRowViewMode(substr($datasource, strlen('entity:')), $view_mode);
          }
        }
        if (str_starts_with($row['type'] ?? '', 'entity:') && isset($row['options']['view_mode'])) {
          $this->installRowViewMode(substr($row['type'], strlen('entity:')), $row['options']['view_mode']);
        }
      }
    }
    $storage = $this->container->get('entity_type.manager')->getStorage('view');
    if ($storage->load($data['id']) === NULL) {
      $storage->create($data)->save();
    }
  }

  /**
   * Installs a shipped Search API index from its recipe copy.
   *
   * A view of an index renders Search API rows, which need the index to exist
   * when the view is saved.
   *
   * @param string $name
   *   The config object name, e.g. `search_api.index.bb_runs`.
   */
  protected function installShippedIndex(string $name): void {
    $path = dirname(__DIR__, 7) . '/recipes/bakers/config/' . $name . '.yml';
    self::assertFileExists($path, "$name is not shipped in recipes/bakers/config.");
    $data = Yaml::parseFile($path);
    self::assertIsArray($data, "$name did not parse as a YAML mapping.");
    $storage = $this->container->get('entity_type.manager')->getStorage('search_api_index');
    if ($storage->load($data['id']) === NULL) {
      $storage->create($data)->save();
    }
  }

  /**
   * Creates a row view mode and its Display Builder display from config/sync.
   */
  protected function installRowViewMode(string $entity_type_id, string $mode): void {
    // The row is built by Display Builder, whose `default` profile it names.
    $this->installConfig(['display_builder']);
    // The repository root, seven levels above this file.
    $dir = dirname(__DIR__, 7) . '/config/sync/';
    $manager = $this->container->get('entity_type.manager');
    // A mode may exist for one bundle only, e.g. the review row of comments.
    $files = ['entity_view_mode' => [$dir . "core.entity_view_mode.$entity_type_id.$mode.yml"]];
    $files['entity_view_display'] = glob($dir . "core.entity_view_display.$entity_type_id.*.$mode.yml") ?: [];
    self::assertNotSame([], $files['entity_view_display'], "No display of $entity_type_id.$mode in config/sync.");
    foreach ($files as $storage_id => $paths) {
      foreach ($paths as $path) {
        $data = Yaml::parseFile($path);
        self::assertIsArray($data, "$path did not parse as a YAML mapping.");
        unset($data['uuid']);
        $storage = $manager->getStorage($storage_id);
        if ($storage->load($data['id']) === NULL) {
          $storage->create($data)->save();
        }
      }
    }
  }

  /**
   * Executes a view and returns the entity ids of its rows, as strings.
   *
   * @param string $view_id
   *   The view to execute.
   * @param array<int, string> $arguments
   *   The contextual filter values, in the view's declared argument order. An
   *   empty array runs the view with NO argument, which for both of these
   *   views is the `access denied` case rather than "everything".
   * @param string $display_id
   *   The display to execute. Default stays the numeric argument contract.
   * @param array<string, string> $exposed
   *   Exposed input, keyed by identifier (the title search uses `title`).
   *
   * @return array<int, string>
   *   The row entity ids.
   */
  protected function viewResultIds(string $view_id, array $arguments = [], string $display_id = 'default', array $exposed = []): array {
    $view = Views::getView($view_id);
    self::assertNotNull($view, "views.view.$view_id is not installed.");
    $view->setDisplay($display_id);
    $view->setArguments($arguments);
    if ($exposed !== []) {
      $view->setExposedInput($exposed);
    }
    $view->preExecute();
    $view->execute();

    $ids = [];
    foreach ($view->result as $row) {
      self::assertNotNull($row->_entity, 'A view row carried no entity.');
      $ids[] = (string) $row->_entity->id();
    }
    return $ids;
  }

  /**
   * Puts a request for the entity's page on the stack.
   *
   * Views placed in a display read their argument from the route, so a view
   * builder render outside a request needs one, workspace included. A machine's
   * page lies under its owner instead.
   */
  protected function onEntityRoute(EntityInterface $entity): void {
    $parameter = $entity->getEntityTypeId();
    if ($entity instanceof BbMachine) {
      $first = 'user';
      $holder = $entity->getOwner();
      $raw = (string) $holder->id();
    }
    else {
      $first = 'bb_workspace';
      $holder = $this->container->get(WorkspaceResolverInterface::class)->resolve($entity);
      $raw = (string) $holder?->getSlug();
    }
    $request = Request::create('/' . $parameter . '/' . $entity->id());
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'entity.' . $parameter . '.canonical');
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, new Route('/{' . $first . '}/' . $parameter . '/{' . $parameter . '}'));
    $request->attributes->set($parameter, $entity);
    $request->attributes->set($first, $holder);
    // The router sets this on real requests; <current> URLs read it.
    $request->attributes->set('_raw_variables', new ParameterBag([
      $first => $raw,
      $parameter => (string) $entity->id(),
    ]));
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
  }

}
