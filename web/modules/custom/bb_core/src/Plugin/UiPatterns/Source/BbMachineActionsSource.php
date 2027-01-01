<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Template\Attribute;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\bb_core\Form\BbRestartRunsForm;
use Drupal\bb_core\Form\OverlayTrigger;
use Drupal\bb_core\Run\RunInterventions;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The machine inspector footer: Enable on a disabled machine, Restart runs.
 *
 * Disable is in the machine's Settings.
 */
#[Source(
  id: 'bb_machine_actions',
  label: new TranslatableMarkup('[bakers.build] Machine actions'),
  description: new TranslatableMarkup('Enable a disabled machine or restart its runs, behind a confirmation.'),
  prop_types: ['slot'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_machine', label: new TranslatableMarkup('Machine'), required: TRUE),
  ],
)]
final class BbMachineActionsSource extends SourcePluginBase {

  /**
   * The current-session account proxy, injected in `create()`.
   */
  protected AccountProxyInterface $currentUser;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->currentUser = $container->get('current_user');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    try {
      $machine = $this->getContextValue('entity');
    }
    catch (\Exception) {
      return [];
    }
    if (!$machine instanceof BbMachineInterface) {
      return [];
    }
    $build = [];
    if (!$machine->isPublished() && $machine->access('disable', $this->currentUser)) {
      $url = $machine->toUrl('disable-form');
      $build['activity'] = [
        '#type' => 'component',
        '#component' => 'bb_theme:button',
        '#attached' => ['library' => ['core/drupal.htmx']],
        '#props' => [
          'label' => (string) $this->t('Enable machine'),
          'href' => $url->toString(),
          'variant' => 'neutral',
          'attributes' => new Attribute(OverlayTrigger::attributes($url)),
        ],
      ];
    }
    if (RunInterventions::mayRestartRuns($machine, $this->currentUser)) {
      $build['restart'] = BbRestartRunsForm::button($machine);
    }
    CacheableMetadata::createFromObject($machine)->addCacheContexts(['user', 'url.path', 'url.query_args'])->addCacheTags(['og_membership_list'])->applyTo($build);
    return $build;
  }

}
