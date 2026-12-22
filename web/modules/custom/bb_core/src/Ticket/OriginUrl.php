<?php

declare(strict_types=1);

namespace Drupal\bb_core\Ticket;

use Drupal\Component\Utility\UrlHelper;

/**
 * The one check for a ticket's origin, shared by the add dialog and the tools.
 */
final class OriginUrl {

  /**
   * The length of the origin field.
   */
  private const MAX_LENGTH = 2048;

  /**
   * The origin as stored: trimmed, or '' for none.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   *   When the value is no absolute http(s) URL of at most 2048 characters.
   */
  public static function clean(string $url): string {
    $url = trim($url);
    if ($url === '') {
      return '';
    }
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    if (mb_strlen($url) > self::MAX_LENGTH || !UrlHelper::isValid($url, TRUE) || !in_array($scheme, ['http', 'https'], TRUE)) {
      throw new TicketInputException('Origin must be a full http or https URL of at most 2048 characters.');
    }
    return $url;
  }

}
