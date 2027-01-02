<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Htmx\Htmx;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\Routing\RedirectDestinationInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Form\BbConductorActionForm;
use Drupal\bb_core\Routing\BbConductorRouteProvider;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The runner's action menu: Disable or Enable, for who may.
 *
 * A machine's runner row passes its runner. In the shell's page header the
 * runner comes from the route, on the runner's Overview only.
 */
#[Source(
  id: 'bb_conductor_menu',
  label: new TranslatableMarkup('[bakers.build] Runner menu'),
  description: new TranslatableMarkup('A menu to disable or enable a runner, behind a confirmation.'),
  prop_types: ['slot'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_conductor', label: new TranslatableMarkup('Runner'), required: FALSE),
  ],
)]
final class BbConductorMenuSource extends SourcePluginBase {

  /**
   * The page a row renders on, where its dialog closes back to.
   */
  protected RedirectDestinationInterface $redirectDestination;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->redirectDestination = $container->get('redirect.destination');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    $build = ['#cache' => ['contexts' => ['route']]];
    $row = $this->rowConductor();
    $conductor = $row ?? $this->pageConductor();
    if ($conductor === NULL) {
      return $build;
    }
    CacheableMetadata::createFromRenderArray($build)
      ->addCacheableDependency($conductor)
      ->addCacheContexts(['user', 'url.path', 'url.query_args'])
      ->addCacheTags(['og_membership_list'])
      ->applyTo($build);
    if (!BbConductorActionForm::mayChangeActivity($conductor)) {
      return $build;
    }
    $back = $row !== NULL ? $this->redirectDestination->get() : NULL;
    // The create-trigger contract: the overlay is the target, and only the
    // answer's `dialog` element is swapped in.
    $attributes = (new Htmx())->get(BbConductorActionForm::confirmationUrl($conductor, TRUE, $back))
      ->target('#bakers-overlay')->select('dialog')->swap('innerHTML')->getAttributes();
    $build['menu'] = [
      '#type' => 'component',
      '#component' => 'bb_theme:action_menu',
      // The dialog's own libraries arrive too late for the first click.
      '#attached' => ['library' => ['core/drupal.htmx']],
      '#props' => [
        'label' => (string) $this->t('Actions for @runner', ['@runner' => BbConductorRouteProvider::title($conductor)]),
        'items' => [
          [
            'label' => (string) ($conductor->get('active')->value ? $this->t('Disable runner') : $this->t('Enable runner')),
            'url' => BbConductorActionForm::confirmationUrl($conductor, FALSE, $back)->toString(),
            'attributes' => $attributes->toArray(),
          ],
        ],
      ],
    ];
    return $build;
  }

  /**
   * The runner a row passes.
   */
  private function rowConductor(): ?BbConductorInterface {
    try {
      $entity = $this->getContextValue('entity');
    }
    catch (\Exception) {
      return NULL;
    }
    return $entity instanceof BbConductorInterface ? $entity : NULL;
  }

  /**
   * The runner whose Overview is the current page.
   */
  private function pageConductor(): ?BbConductorInterface {
    if ($this->routeMatch->getRouteName() !== 'entity.bb_conductor.canonical') {
      return NULL;
    }
    $entity = $this->routeMatch->getParameter('bb_conductor');
    return $entity instanceof BbConductorInterface ? $entity : NULL;
  }

}
