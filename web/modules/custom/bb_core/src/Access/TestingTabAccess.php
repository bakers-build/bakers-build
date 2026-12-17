<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Ticket\ReadyToTestLabel;

/**
 * The ticket's Testing tab opens only while the ticket is ready to test.
 *
 * Applies to every account, so nobody tests before the work is ready.
 */
final class TestingTabAccess {

  /**
   * Allowed while the ticket carries the ready-to-test label.
   */
  public function access(BbTicketInterface $bb_ticket): AccessResultInterface {
    return AccessResult::allowedIf(ReadyToTestLabel::has($bb_ticket))->addCacheableDependency($bb_ticket);
  }

}
