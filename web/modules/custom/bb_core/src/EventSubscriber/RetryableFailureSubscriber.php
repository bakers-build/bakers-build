<?php

declare(strict_types=1);

namespace Drupal\bb_core\EventSubscriber;

use Drupal\bb_core\RetryableFailure;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Answers a wrapped retryable failure as its own 503 with Retry-After.
 *
 * Runs before JSON:API and core format the exception, so they see the 503
 * instead of the EntityStorageException a save wraps it in.
 */
final class RetryableFailureSubscriber implements EventSubscriberInterface {

  /**
   * Replaces the throwable with the retryable failure in its chain.
   */
  public function onException(ExceptionEvent $event): void {
    $retryable = RetryableFailure::find($event->getThrowable());
    if ($retryable !== NULL) {
      $event->setThrowable($retryable);
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::EXCEPTION => ['onException', 128]];
  }

}
