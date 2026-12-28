<?php

declare(strict_types=1);

namespace Drupal\bb_track\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Statistics\BillingSheetDetailPage;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The breadcrumb or sub-line of the shell header on a billing sheet's page.
 *
 * Empty on every other route.
 */
#[Source(
  id: 'bb_track_billing_sheet_header',
  label: new TranslatableMarkup('[bakers.build] Billing sheet header'),
  description: new TranslatableMarkup('The breadcrumb, or the account and period, of the billing sheet page.'),
  prop_types: ['slot'],
)]
final class BillingSheetHeaderSource extends SourcePluginBase implements ContainerFactoryPluginInterface {

  /**
   * The page the header belongs to.
   */
  protected BillingSheetDetailPage $page;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->page = $container->get('bb_track.billing_sheet_detail_page');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function defaultSettings(): array {
    return ['part' => 'subline'];
  }

  /**
   * {@inheritdoc}
   */
  public function settingsForm(array $form, FormStateInterface $form_state): array {
    $form['part'] = [
      '#type' => 'select',
      '#title' => $this->t('Part'),
      '#options' => ['breadcrumb' => $this->t('Breadcrumb'), 'subline' => $this->t('Sub-line')],
      '#default_value' => $this->getSetting('part'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    $build = [];
    $cache = (new CacheableMetadata())->addCacheContexts(['url.path', 'route']);
    $sheet = $this->routeMatch->getParameter('bb_track_billing_sheet');
    $workspace = $this->routeMatch->getParameter('bb_workspace');
    // The route's own check decides who gets here.
    if ($this->routeMatch->getRouteName() === 'entity.bb_track_billing_sheet.canonical'
      && $sheet instanceof BillingSheet && $workspace instanceof BbWorkspaceInterface
      && (int) $sheet->get('workspace_id')->target_id === (int) $workspace->id()) {
      $build = $this->getSetting('part') === 'breadcrumb'
        ? $this->page->breadcrumb($workspace)
        : ['#plain_text' => $this->page->subline($sheet)];
      // A draft reads its account live.
      $cache->setCacheMaxAge(0);
    }
    $cache->applyTo($build);
    return $build;
  }

}
