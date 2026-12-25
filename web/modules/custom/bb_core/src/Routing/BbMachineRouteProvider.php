<?php

declare(strict_types=1);

namespace Drupal\bb_core\Routing;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\entity\Routing\AdminHtmlRouteProvider;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\bb_core\Form\BbContentEntityDeleteForm;
use Drupal\bb_core\Form\BbRestartRunsForm;
use Symfony\Component\Routing\Route;

/**
 * Uses the full Display Builder view for the canonical machine screen.
 *
 * The product Overview is core's `_entity_view: bb_machine.full`, whose
 * cards only show the machine; its Settings tab edits it. Only the title
 * callback is replaced. Do not add a controller that merely renders the view
 * mode.
 *
 * @see \Drupal\bb_core\Routing\BbConductorRouteProvider
 */
final class BbMachineRouteProvider extends AdminHtmlRouteProvider {

  /**
   * The line under the page title, by route.
   */
  private const DESCRIPTIONS = [
    'entity.bb_machine.canonical' => 'This machine and its details.',
    'bb_core.bb_machine.settings' => "Change this machine's settings.",
    'entity.bb_machine.restart_form' => 'Restart the runs on this machine.',
    'entity.bb_machine.delete_form' => 'Confirm the deletion of this machine.',
    'entity.bb_machine.disable_form' => 'Stop every runner of this machine taking work.',
  ];

  /**
   * Titles the machine, falling back to its host key when the name is blank.
   *
   * Core's `EntityController::title()` titles the FIRST entity parameter, and
   * on `/user/{user}/machine/{bb_machine}` that is the account.
   */
  public static function title(BbMachineInterface $bb_machine): string {
    $label = trim((string) $bb_machine->label());
    return $label !== '' ? $label : $bb_machine->getHostKey();
  }

  /**
   * {@inheritdoc}
   *
   * Adds Settings, and the former `/edit` url, which the card route
   * subscriber retires to a redirect onto the Overview.
   */
  public function getRoutes(EntityTypeInterface $entity_type) {
    $collection = parent::getRoutes($entity_type);
    $delete = $collection->get('entity.bb_machine.delete_form');
    if ($delete !== NULL) {
      // Core titles the route's first entity, which here is the account.
      $delete->setDefault('_title_callback', BbContentEntityDeleteForm::class . '::title');
      $this->pinOwner($delete);
      $this->cookieOnly($delete);
    }
    $retired = new Route('/user/{user}/machine/{bb_machine}/edit');
    $retired->setOption('parameters', ['bb_machine' => ['type' => 'entity:bb_machine']]);
    $this->pinUserArea($retired);
    $collection->add('bb_core.bb_machine.edit_retired', $retired);
    $settings = new Route('/user/{user}/machine/{bb_machine}/settings', [
      '_entity_form' => 'bb_machine.settings',
    ], ['_entity_access' => 'bb_machine.update']);
    $settings->setOption('parameters', ['bb_machine' => ['type' => 'entity:bb_machine']]);
    $this->pinUserArea($settings);
    $collection->add('bb_core.bb_machine.settings', $settings);
    // Restart runs: a dialog over the Overview with JavaScript, a page without.
    $restart = new Route('/user/{user}/machine/{bb_machine}/restart', [
      '_entity_form' => 'bb_machine.restart',
      '_title' => 'Restart runs',
    ], ['_custom_access' => BbRestartRunsForm::class . '::access']);
    $restart->setOption('parameters', ['bb_machine' => ['type' => 'entity:bb_machine']]);
    $this->pinOwner($restart);
    $collection->add('entity.bb_machine.restart_form', $restart);
    // Disable stops every runner. It needs delete access like Delete beside it:
    // a workspace admin's update opens the SSH user only.
    $disable = new Route('/user/{user}/machine/{bb_machine}/disable', [
      '_entity_form' => 'bb_machine.disable',
    ], ['_entity_access' => 'bb_machine.delete']);
    $disable->setOption('parameters', ['bb_machine' => ['type' => 'entity:bb_machine']]);
    $this->pinOwner($disable);
    $this->cookieOnly($disable);
    $collection->add('entity.bb_machine.disable_form', $disable);
    foreach (self::DESCRIPTIONS as $name => $description) {
      $collection->get($name)?->setDefault('_description', $description);
    }
    return $collection;
  }

  /**
   * {@inheritdoc}
   *
   * Core's canonical route, with the view mode pinned and the TITLE callback
   * replaced. The body is unaffected: `_entity_view` resolves its subject by
   * key.
   */
  protected function getCanonicalRoute(EntityTypeInterface $entity_type): ?Route {
    $route = parent::getCanonicalRoute($entity_type);
    if ($route === NULL) {
      return NULL;
    }
    $defaults = $route->getDefaults();
    $defaults['_entity_view'] = 'bb_machine.full';
    unset($defaults['_controller']);
    $route->setDefaults($defaults);
    $this->pinUserArea($route);
    return $route;
  }

  /**
   * Titles the machine and upcasts its owner.
   */
  private function pinUserArea(Route $route): void {
    $defaults = $route->getDefaults();
    $defaults['_title_callback'] = static::class . '::title';
    unset($defaults['_title'], $defaults['_title_callback_arguments']);
    $route->setDefaults($defaults);
    $this->pinOwner($route);
  }

  /**
   * Accepts a browser session only.
   *
   * The OAuth2 provider of simple_oauth is global, so a route without `_auth`
   * would accept an owner's bearer token.
   */
  private function cookieOnly(Route $route): void {
    $route->setOption('_auth', ['cookie']);
  }

  /**
   * Upcasts `{user}`, which must be the owner.
   *
   * A foreign account in the path is 404 once `_entity_access` has passed;
   * otherwise that check's 403 wins.
   */
  private function pinOwner(Route $route): void {
    $parameters = $route->getOption('parameters') ?? [];
    $parameters['user'] = ['type' => 'entity:user'];
    $route->setOption('parameters', $parameters);
    $route->setRequirement('user', '\d+');
    $route->setRequirement('_bb_machine_owner_match', 'TRUE');
  }

}
