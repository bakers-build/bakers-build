<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\views\Views;

/**
 * Renders a list display and asserts each row's name opens its detail.
 */
trait ListRowLinkTestTrait {

  /**
   * Renders a view display in the product theme.
   *
   * @param string $view_id
   *   The view.
   * @param string $display_id
   *   The display.
   * @param list<string> $args
   *   The contextual arguments.
   */
  protected function renderListDisplay(string $view_id, string $display_id, array $args): string {
    $this->container->get('theme_installer')->install(['bb_theme']);
    $this->config('system.theme')->set('default', 'bb_theme')->save();
    $view = Views::getView($view_id);
    self::assertNotNull($view);
    $build = $view->preview($display_id, $args);
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Each row's first link is its detail; its row actions may follow.
   *
   * A row runs up to the next row: its actions nest lists of their own.
   *
   * @param string $html
   *   The rendered list.
   * @param list<string> $hrefs
   *   The expected detail paths, one per row, in any order.
   *
   * @return list<string>
   *   Each row's markup, in list order.
   */
  protected function assertRowsLinkToTheirDetail(string $html, array $hrefs): array {
    $rows = [];
    $firsts = [];
    foreach (array_slice(preg_split('/<(?:li\b[^>]*\bdata-list-item\b|tr[^>]*class="[^"]*table__row)/', $html) ?: [], 1) as $row) {
      // A row without a link lists as '', which no detail path matches.
      $firsts[] = preg_match('/<a\s[^>]*href="([^"]*)"/', $row, $link) ? html_entity_decode($link[1]) : '';
      $rows[] = $row;
    }
    self::assertEqualsCanonicalizing($hrefs, $firsts);
    return $rows;
  }

}
