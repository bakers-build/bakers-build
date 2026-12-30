<?php

declare(strict_types=1);

namespace Drupal\bb_change_log;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;

/**
 * Logs a change of every entity whose own cache tag is invalidated.
 *
 * Whoever writes an entity past its storage has to invalidate its tag, so this
 * also sees the direct writes that no entity hook sees. Core calls it inside
 * the transaction of a save.
 */
final class ChangeTagsInvalidator implements CacheTagsInvalidatorInterface {

  public function __construct(private readonly ChangeLog $log) {
  }

  /**
   * {@inheritdoc}
   */
  public function invalidateTags(array $tags): void {
    $ids = [];
    foreach ($tags as $tag) {
      if (preg_match('/^(' . implode('|', ChangeLog::TYPES) . '):(\d+)$/D', $tag, $match) === 1) {
        $ids[$match[1]][] = (int) $match[2];
      }
    }
    foreach ($ids as $type => $changed) {
      $this->log->changed($type, $changed);
    }
  }

}
