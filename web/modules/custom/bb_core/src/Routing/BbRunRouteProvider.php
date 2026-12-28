<?php

declare(strict_types=1);

namespace Drupal\bb_core\Routing;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\entity\Routing\AdminHtmlRouteProvider;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\TicketRun;
use Symfony\Component\Routing\Route;

/**
 * Ticket-relative canonical and overlay views for a run.
 *
 * Edit and delete stay on the un-nested workspace paths.
 */
final class BbRunRouteProvider extends AdminHtmlRouteProvider {

  /**
   * The line under the page title, by route.
   */
  private const DESCRIPTIONS = [
    'entity.bb_run.add_form' => 'Add a run to a ticket.',
    'entity.bb_run.canonical' => 'This run, with its details and its log.',
    'entity.bb_run.overlay' => 'This run at a glance.',
    'entity.bb_run.edit_form' => "Change this run's details.",
    'entity.bb_run.delete_form' => 'Confirm the deletion of this run.',
  ];

  /**
   * Titles the run as "Run #id".
   */
  public static function title(BbRunInterface $bb_run): string {
    return (string) new TranslatableMarkup('Run #@id', ['@id' => $bb_run->id()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getRoutes(EntityTypeInterface $entity_type) {
    $collection = parent::getRoutes($entity_type);
    $overlay = $this->overlayRoute($entity_type);
    if ($overlay !== NULL) {
      $collection->add('entity.bb_run.overlay', $overlay);
    }
    foreach (self::DESCRIPTIONS as $name => $description) {
      $collection->get($name)?->setDefault('_description', $description);
    }
    return $collection;
  }

  /**
   * {@inheritdoc}
   */
  protected function getCanonicalRoute(EntityTypeInterface $entity_type): ?Route {
    $route = parent::getCanonicalRoute($entity_type);
    return $route === NULL ? NULL : $this->pinProductView($route, 'bb_run.full');
  }

  /**
   * {@inheritdoc}
   */
  protected function getAddFormRoute(EntityTypeInterface $entity_type): ?Route {
    // The path carries no bundle, and only a claim creates a thread's run.
    return parent::getAddFormRoute($entity_type)?->setRequirement('_entity_create_access', 'bb_run:ticket');
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditFormRoute(EntityTypeInterface $entity_type): ?Route {
    return parent::getEditFormRoute($entity_type)?->setRequirement('_custom_access', self::class . '::editAccess');
  }

  /**
   * Only a ticket's run has the page its edit form returns to.
   */
  public static function editAccess(BbRunInterface $bb_run): AccessResultInterface {
    return AccessResult::allowedIf($bb_run instanceof TicketRun)->addCacheableDependency($bb_run);
  }

  /**
   * The overlay body, so island_dialog does not wrap the canonical page.
   */
  private function overlayRoute(EntityTypeInterface $entity_type): ?Route {
    if (!$entity_type->hasLinkTemplate('overlay')) {
      return NULL;
    }
    $route = new Route($entity_type->getLinkTemplate('overlay'));
    $route->setDefault('_entity_view', 'bb_run.overlay');
    $route->setRequirement('_entity_access', 'bb_run.view');
    $route->setOption('parameters', [
      'bb_run' => ['type' => 'entity:bb_run'],
    ]);
    return $this->pinProductView($route, 'bb_run.overlay');
  }

  /**
   * Pins the view mode, title, ticket upcast and parentage check.
   */
  private function pinProductView(Route $route, string $view): Route {
    $defaults = $route->getDefaults();
    $defaults['_entity_view'] = $view;
    unset($defaults['_controller'], $defaults['_title'], $defaults['_title_callback_arguments']);
    $defaults['_title_callback'] = static::class . '::title';
    $route->setDefaults($defaults);
    $parameters = $route->getOption('parameters') ?? [];
    $parameters['bb_run'] = $parameters['bb_run'] ?? ['type' => 'entity:bb_run'];
    $parameters['bb_ticket'] = ['type' => 'entity:bb_ticket'];
    $route->setOption('parameters', $parameters);
    $route->setRequirement('_bb_run_parentage_match', 'TRUE');
    return $route;
  }

}
