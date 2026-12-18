<?php

declare(strict_types=1);

namespace Drupal\bb_addon\Preview;

use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_addon\Controller\PreviewGateController;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_inbox\Entity\BbInboxMessageInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Redirects to a link answer; one on the preview zone goes through the gate.
 */
final class GateEntry {

  /**
   * How long the entry token lasts: one redirect.
   */
  private const TOKEN_TTL = 120;

  public function __construct(
    private readonly PreviewSettings $settings,
    private readonly PreviewEntries $entries,
    private readonly GateToken $tokens,
    private readonly RequestStack $requestStack,
    private readonly AccountInterface $currentUser,
    private readonly PreviewNames $names,
  ) {}

  /**
   * The uncached redirect to the answer, or to its gate entry.
   */
  public function redirect(string $url, BbTicketInterface $ticket, string $key, BbInboxMessageInterface $message): TrustedRedirectResponse {
    $response = new TrustedRedirectResponse($this->url($url, $ticket, $key, $message));
    $response->headers->set('Cache-Control', 'no-store');
    $response->getCacheableMetadata()->setCacheMaxAge(0);
    return $response;
  }

  /**
   * The gate entry for a preview answer: a host-bound token and the path.
   *
   * The path is the one the visitor was on when the gate sent them back in,
   * else the answer's own; credentials in the answer never reach the URL.
   * Any other answer is returned unchanged.
   */
  private function url(string $url, BbTicketInterface $ticket, string $key, BbInboxMessageInterface $message): string {
    $parts = parse_url($url);
    $host = strtolower((string) ($parts['host'] ?? ''));
    if (!$this->settings->isPreviewHost($host) || $host !== $this->assignedHost($ticket, $key)) {
      return $url;
    }
    $this->entries->set($host, (string) $ticket->uuid(), $key, $message->payload());
    $session = $this->requestStack->getSession();
    $saved = (array) $session->get(PreviewGateController::SESSION_KEY, []);
    $answered = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    $to = $saved[$host] ?? PreviewGateController::onHost($answered);
    unset($saved[$host]);
    $session->set(PreviewGateController::SESSION_KEY, $saved);
    $origin = ($parts['scheme'] ?? 'https') . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
    $token = $this->tokens->mint($host, (int) $this->currentUser->id(), self::TOKEN_TTL, GateToken::ENTRY);
    return $origin . PreviewGateController::ENTRY_PATH . '?' . http_build_query(['t' => $token, 'to' => $to]);
  }

  /**
   * The host the server assigned to this ticket's link, if any.
   *
   * A runner answers with any URL; only its own assigned host gets a token.
   */
  private function assignedHost(BbTicketInterface $ticket, string $key): ?string {
    $conductor = $ticket->getConductor();
    if ($conductor === NULL) {
      return NULL;
    }
    try {
      return $this->names->assigned($conductor, $ticket, $key) . '.' . $this->settings->domain();
    }
    catch (\LengthException) {
      return NULL;
    }
  }

}
