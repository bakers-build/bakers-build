<?php

declare(strict_types=1);

namespace Drupal\bb_addon\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Url;
use Drupal\bb_addon\Preview\GateToken;
use Drupal\bb_addon\Preview\PreviewEntries;
use Drupal\bb_addon\Preview\PreviewNames;
use Drupal\bb_addon\Preview\PreviewRoutes;
use Drupal\bb_addon\Preview\PreviewSettings;
use Drupal\bb_core\Entity\BbTicketInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The preview gate nginx asks on every preview request, and its way back in.
 *
 * The gate answers 200 to pass, or 401 with `X-Gate-Location` (and maybe
 * `X-Gate-Set-Cookie`), which nginx turns into a redirect.
 */
final class PreviewGateController implements ContainerInjectionInterface {

  /**
   * The gate cookie, set on the preview host only.
   */
  public const COOKIE = 'bakers_preview';

  /**
   * The path on the preview host that trades an entry token for the cookie.
   */
  public const ENTRY_PATH = '/.bakers/gate';

  /**
   * The session key of the paths to return to, per preview host.
   */
  public const SESSION_KEY = 'bb_preview_to';

  /**
   * How long the gate cookie lasts: access is checked when it is minted.
   */
  private const COOKIE_TTL = 28800;

  public function __construct(
    private readonly PreviewSettings $settings,
    private readonly GateToken $tokens,
    private readonly PreviewEntries $entries,
    private readonly EntityRepositoryInterface $entityRepository,
    private readonly RequestStack $requestStack,
    private readonly TimeInterface $time,
    private readonly PreviewRoutes $routes,
    private readonly PreviewNames $names,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(PreviewSettings::class),
      $container->get(GateToken::class),
      $container->get(PreviewEntries::class),
      $container->get('entity.repository'),
      $container->get('request_stack'),
      $container->get('datetime.time'),
      $container->get(PreviewRoutes::class),
      $container->get(PreviewNames::class),
    );
  }

  /**
   * Decides one preview request; nginx passes the original URI in a header.
   */
  public function gate(Request $request): Response {
    $host = strtolower($request->getHost());
    if (!$this->settings->isPreviewHost($host)) {
      return self::answer(Response::HTTP_FORBIDDEN);
    }
    // Down at once when the runner's token is revoked or the proxy is gone.
    $conductor = $this->routes->conductorOf($host);
    if ($conductor === NULL || !$this->names->isServing($conductor)) {
      return self::answer(Response::HTTP_FORBIDDEN);
    }
    $uri = (string) $request->headers->get('X-Original-URI', '/');
    [$path, $query] = explode('?', $uri, 2) + ['', ''];
    if ($path === self::ENTRY_PATH) {
      parse_str($query, $arguments);
      $to = self::onHost($arguments['to'] ?? NULL);
      $uid = $this->tokens->verify(is_string($arguments['t'] ?? NULL) ? $arguments['t'] : '', $host, GateToken::ENTRY);
      if ($uid === NULL) {
        return $this->toEntryPoint($host, $to);
      }
      $cookie = Cookie::create(self::COOKIE, $this->tokens->mint($host, $uid, self::COOKIE_TTL, GateToken::COOKIE), $this->time->getCurrentTime() + self::COOKIE_TTL, '/', NULL, $request->isSecure(), TRUE, FALSE, Cookie::SAMESITE_LAX);
      return self::answer(Response::HTTP_UNAUTHORIZED, [
        'X-Gate-Location' => $to,
        'X-Gate-Set-Cookie' => (string) $cookie,
      ]);
    }
    $cookie = $request->cookies->get(self::COOKIE);
    if (is_string($cookie) && $this->tokens->verify($cookie, $host, GateToken::COOKIE) !== NULL) {
      return self::answer(Response::HTTP_OK, ['X-Gate-Cookie' => self::withoutGateCookie((string) $request->headers->get('Cookie', ''))]);
    }
    return $this->toEntryPoint($host, self::onHost($uri));
  }

  /**
   * Remembers where to return on the host, then opens the link that made it.
   */
  public function enter(string $host, Request $request): Response {
    $host = strtolower($host);
    $entry = $this->settings->isPreviewHost($host) ? $this->entries->get($host) : NULL;
    $ticket = $entry === NULL ? NULL : $this->entityRepository->loadEntityByUuid('bb_ticket', $entry['ticket']);
    if (!$ticket instanceof BbTicketInterface) {
      throw new NotFoundHttpException();
    }
    $session = $this->requestStack->getSession();
    $session->set(self::SESSION_KEY, [$host => self::onHost($request->query->get('to'))] + (array) $session->get(self::SESSION_KEY, []));
    $url = Url::fromRoute('bb_addon.link_entry', $ticket->toUrl()->getRouteParameters() + ['key' => $entry['key']], ['query' => $entry['query']]);
    $response = new RedirectResponse($url->toString());
    $response->headers->set('Cache-Control', 'no-store');
    return $response;
  }

  /**
   * A path on the same host, or `/`: never `//other`, a scheme or a header.
   */
  public static function onHost(mixed $to): string {
    return is_string($to) && preg_match('#^/(?![/\\\\])[^\x00-\x20\x7f]*$#', $to) === 1 ? $to : '/';
  }

  /**
   * Sends the visitor to the app's entry point for the host.
   */
  private function toEntryPoint(string $host, string $to): Response {
    return self::answer(Response::HTTP_UNAUTHORIZED, [
      'X-Gate-Location' => $this->settings->appUrl() . '/_preview/enter/' . $host . '?to=' . rawurlencode($to),
    ]);
  }

  /**
   * The request's cookies without the gate cookie, for the app behind it.
   */
  private static function withoutGateCookie(string $header): string {
    $pairs = array_filter(array_map('trim', explode(';', $header)), static fn (string $pair): bool => $pair !== '' && !str_starts_with($pair, self::COOKIE . '='));
    return implode('; ', $pairs);
  }

  /**
   * An empty, uncached answer for nginx.
   *
   * @param int $status
   *   The status.
   * @param array<string, string> $headers
   *   The gate headers.
   */
  private static function answer(int $status, array $headers = []): Response {
    return new Response('', $status, $headers + ['Cache-Control' => 'no-store']);
  }

}
