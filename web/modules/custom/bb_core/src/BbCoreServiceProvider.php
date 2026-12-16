<?php

declare(strict_types=1);

namespace Drupal\bb_core;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\bb_core\EventSubscriber\ForwardedBasicAuthSubscriber;
use Drupal\bb_core\Hook\LoadedEntityChecksumHooks;
use Drupal\bb_core\JsonApi\BbResourceTypeRepository;
use Drupal\bb_core\JsonApi\FreshNormalizationCacher;
use Drupal\bb_core\Storage\PreviewSampleEntityGenerator;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Swaps in the authentication subscriber, JSON:API and UI Patterns services.
 *
 * A class swap rather than a decorator, because the method that has to change
 * — ResourceTypeRepository::createResourceType() — is protected and a decorator
 * cannot reach it. Drupal discovers this class by name: it must stay
 * <CamelCasedModuleName>ServiceProvider in the module's top-level namespace.
 */
final class BbCoreServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container): void {
    // A class swap: both the authentication and the post-routing filter step
    // of the same subscriber change.
    $container->getDefinition('authentication_subscriber')
      ->setClass(ForwardedBasicAuthSubscriber::class)
      ->addArgument(new Reference('session_configuration'));
    // has()/findDefinition() follow the alias ui_patterns 2.0.23 made of it.
    if ($container->has('ui_patterns.sample_entity_generator')) {
      $container->findDefinition('ui_patterns.sample_entity_generator')
        ->setClass(PreviewSampleEntityGenerator::class);
    }
    if (!$container->hasDefinition('jsonapi.resource_type.repository')) {
      // The jsonapi module is optional; nothing to do when it is absent.
      return;
    }
    // The CLI refuses a list whose document names withheld rows; since 11.5 core
    // reports them in `meta.omitted` only with this parameter.
    $container->setParameter('jsonapi.debug', TRUE);
    $container->getDefinition('jsonapi.resource_type.repository')
      ->setClass(BbResourceTypeRepository::class);
    // A class swap too: the cacher is also the terminate subscriber that
    // writes the cache, which a decorator would split from its pending items.
    $container->getDefinition('jsonapi.normalization_cacher')
      ->setClass(FreshNormalizationCacher::class)
      ->addMethodCall('setLoadedEntityChecksums', [new Reference(LoadedEntityChecksumHooks::class)]);
  }

}
