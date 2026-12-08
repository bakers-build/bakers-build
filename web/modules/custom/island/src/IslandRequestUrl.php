<?php

declare(strict_types=1);

namespace Drupal\island;

use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\Request;

/**
 * The URL of the page an island posts back to.
 */
final class IslandRequestUrl {

  /**
   * Returns the request path and query, without the fragment-negotiation keys.
   */
  public static function forRequest(?Request $request): Url {
    $query = $request?->query->all() ?? [];
    unset($query['ajax_page_state'], $query['_wrapper_format']);
    return Url::fromUri('base:' . ltrim(rawurldecode($request?->getPathInfo() ?? '/'), '/'), ['query' => $query]);
  }

}
