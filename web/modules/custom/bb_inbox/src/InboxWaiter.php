<?php

declare(strict_types=1);

namespace Drupal\bb_inbox;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_inbox\Entity\BbInboxMessageInterface;

/**
 * Waits a bounded time for the conductor's answer to a message.
 */
class InboxWaiter {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Reloads the message once a second until it is answered or time is up.
   *
   * @param \Drupal\bb_inbox\Entity\BbInboxMessageInterface $message
   *   The sent message.
   * @param int $seconds
   *   The longest wait.
   *
   * @return \Drupal\bb_inbox\Entity\BbInboxMessageInterface
   *   The latest stored state: done or failed when answered in time.
   */
  public function await(BbInboxMessageInterface $message, int $seconds): BbInboxMessageInterface {
    $storage = $this->entityTypeManager->getStorage('bb_inbox_message');
    for ($second = 0; $second < $seconds && !self::answered($message); $second++) {
      sleep(1);
      $storage->resetCache([$message->id()]);
      $fresh = $storage->load($message->id());
      assert($fresh instanceof BbInboxMessageInterface);
      $message = $fresh;
    }
    return $message;
  }

  /**
   * Whether the conductor answered the message.
   */
  private static function answered(BbInboxMessageInterface $message): bool {
    return in_array($message->status(), [BbInboxMessageInterface::STATUS_DONE, BbInboxMessageInterface::STATUS_FAILED], TRUE);
  }

}
