<?php

declare(strict_types=1);

namespace Drupal\bb_addon;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_inbox\Entity\BbInboxMessageInterface;

/**
 * Puts an access gate in front of a link answer; a module may provide it.
 *
 * Without one, following a link redirects to the answer as it is.
 */
interface LinkAnswerGateInterface {

  /**
   * The URL to redirect to for the answer, the answer's own if not gated.
   */
  public function url(string $url, BbTicketInterface $ticket, string $key, BbInboxMessageInterface $message): string;

}
