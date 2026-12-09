<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\views\style;

use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Field\PageComputedItemListInterface;
use Drupal\views\Attribute\ViewsStyle;
use Drupal\views\Plugin\views\style\StylePluginBase;

/**
 * Arranges rendered entity rows as one `bb_theme:list`.
 *
 * The row plugin renders each result as its entity in a row view mode, so
 * the row's look lives on the entity; this style only hands the rows to the
 * theme's `views-view-bb-rows.html.twig`, which puts them in the list's
 * `rows` slot.
 */
#[ViewsStyle(
  id: 'bb_rows',
  title: new TranslatableMarkup('bakers.build rows'),
  help: new TranslatableMarkup('Lists the rendered rows, one entity each.'),
  theme: 'views_view_bb_rows',
  display_types: ['normal'],
)]
final class BbRows extends StylePluginBase {

  /**
   * {@inheritdoc}
   */
  protected $usesRowPlugin = TRUE;

  /**
   * {@inheritdoc}
   *
   * A grouped set renders under a ruled heading, such as the day of a
   * timeline; without a grouping field the rows stay one set.
   */
  protected $usesGrouping = TRUE;

  /**
   * {@inheritdoc}
   */
  protected $usesRowClass = FALSE;

  /**
   * {@inheritdoc}
   *
   * The rows never render fields, but a filter may need field handlers: the
   * `combine` search reads the fields it matches on. A listing keeps those
   * fields, excluded; without fields this builds nothing.
   */
  public function usesFields(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   *
   * `list` off hands the rows over bare, for rows that are no list items.
   *
   * @return array<string, mixed>
   *   The option defaults.
   */
  protected function defineOptions() {
    $options = parent::defineOptions();
    $options['list'] = ['default' => TRUE];
    return $options;
  }

  /**
   * {@inheritdoc}
   *
   * Computes the page's batched computed fields before any row renders, so a
   * row reads its value instead of querying for it.
   */
  public function preRender($result): void {
    parent::preRender($result);
    $by_type = [];
    foreach ($result as $row) {
      // A Search API row carries its loaded object; an SQL row its entity.
      $entity = isset($row->_object) ? $row->_object->getValue() : ($row->_entity ?? NULL);
      if ($entity instanceof FieldableEntityInterface && !$entity->isNew()) {
        $by_type[$entity->getEntityTypeId()][$entity->id()] = $entity;
      }
    }
    foreach ($by_type as $entities) {
      foreach (reset($entities)->getFieldDefinitions() as $name => $definition) {
        $class = $definition->getClass();
        if (!is_subclass_of($class, PageComputedItemListInterface::class)) {
          continue;
        }
        foreach ($class::valuesFor($entities, $name) as $id => $value) {
          if (isset($entities[$id])) {
            $entities[$id]->get($name)->setValue($value);
          }
        }
      }
    }
  }

}
