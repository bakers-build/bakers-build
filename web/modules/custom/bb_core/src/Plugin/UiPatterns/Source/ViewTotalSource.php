<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;

/**
 * A listing's total as text, e.g. "248 tickets", for its filter row.
 *
 * ListingToolbarHooks words it next to the toolbar it builds (BAKERS-466).
 */
#[Source(
  id: self::ID,
  label: new TranslatableMarkup('[View] Total'),
  description: new TranslatableMarkup('The total of a listing, e.g. "248 tickets".'),
  prop_types: ['string'],
  tags: ['views'],
  context_requirements: ['views:style'],
)]
final class ViewTotalSource extends SourcePluginBase {

  /**
   * The plugin ID.
   */
  public const ID = 'bb_view_total';

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    try {
      $variables = $this->getContextValue('ui_patterns_views:variables');
    }
    catch (\Throwable) {
      // Outside a rendered view (Display Builder's preview) there is no total.
      return '';
    }
    return is_array($variables) ? (string) ($variables['bb_total_label'] ?? '') : '';
  }

}
