<?php

declare(strict_types=1);

namespace Drupal\bb_core\EventSubscriber;

use Drupal\Core\EventSubscriber\RedirectResponseSubscriber;
use Drupal\Core\Routing\LocalRedirectResponse;
use Drupal\bb_core\PathProcessor\BbWorkspacePathProcessor;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sends the former `conductor` web paths to their `runner` paths.
 *
 * The runner was called conductor; bookmarks and links in tickets and
 * comments still carry those paths. Runs before routing and loads nothing, so
 * the target path alone decides access. Only GET and HEAD are redirected: a
 * form post must not turn into a GET.
 */
final class ConductorPathRedirectSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly RedirectResponseSubscriber $redirectResponseSubscriber,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Before the router (32) and the workspace path processing it triggers.
    return [KernelEvents::REQUEST => ['onRequest', 300]];
  }

  /**
   * Answers a former path with 301 to its runner path, query kept.
   */
  public function onRequest(RequestEvent $event): void {
    $request = $event->getRequest();
    if (!$event->isMainRequest() || !$request->isMethodSafe()) {
      return;
    }
    $path = self::newPath($request->getPathInfo());
    if ($path === NULL) {
      return;
    }
    $query = (string) $request->server->get('QUERY_STRING', '');
    $url = $request->getSchemeAndHttpHost() . $request->getBasePath() . $path . ($query !== '' ? '?' . $query : '');
    // A `destination` query parameter belongs to the runner page, not to this
    // redirect.
    $this->redirectResponseSubscriber->setIgnoreDestination();
    $event->setResponse(new LocalRedirectResponse($url, 301));
  }

  /**
   * Maps a former conductor path to its runner path.
   *
   * @return string|null
   *   The runner path, or NULL when the path is not a former one.
   */
  public static function newPath(string $path): ?string {
    $patterns = [
      '#^/(?!' . BbWorkspacePathProcessor::PREFIX . '/)([^/]+)/conductor/([^/]+)(/(?:action|restart|delete|settings))?/?$#' => '/$1/runner/$2$3',
      '#^/(?!' . BbWorkspacePathProcessor::PREFIX . '/)([^/]+)/project/([^/]+)/conductors/?$#' => '/$1/project/$2/runners',
      '#^/user/([^/]+)/conductors/?$#' => '/user/$1/runners',
    ];
    foreach ($patterns as $pattern => $replacement) {
      if (preg_match($pattern, $path) === 1) {
        return (string) preg_replace($pattern, $replacement, $path);
      }
    }
    return NULL;
  }

}
