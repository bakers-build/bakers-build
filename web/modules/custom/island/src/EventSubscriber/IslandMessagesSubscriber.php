<?php

declare(strict_types=1);

namespace Drupal\island\EventSubscriber;

use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\island\Plugin\Island\Messages;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Hands an htmx answer the messages nothing in it rendered.
 *
 * An island, dialog or in-place form answer is a fragment without the page's
 * messages place, so a save's confirmation would wait for the next page.
 * Appended last, after every placeholder of the answer took its share.
 */
final class IslandMessagesSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly MessengerInterface $messenger,
    private readonly RendererInterface $renderer,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After the dynamic page cache stored the answer (100), so no cached
    // fragment carries one visitor's message.
    return [KernelEvents::RESPONSE => ['onResponse', -100]];
  }

  /**
   * Appends the leftover messages as an out-of-band fragment.
   */
  public function onResponse(ResponseEvent $event): void {
    $request = $event->getRequest();
    $response = $event->getResponse();
    // A navigating answer is never swapped: the next page shows them.
    if (!$event->isMainRequest()
      || !$request->headers->has('HX-Request')
      || $response->isRedirection()
      || !$response->isSuccessful()
      || $response->headers->has('HX-Location')
      || $response->headers->has('HX-Redirect')
      || $response->headers->has('HX-Refresh')
      || !str_starts_with((string) $response->headers->get('Content-Type', 'text/html'), 'text/html')
      || $this->messenger->all() === []) {
      return;
    }
    $build = Messages::outOfBand();
    $response->setContent($response->getContent() . $this->renderer->renderInIsolation($build));
  }

}
