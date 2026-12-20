<?php

declare(strict_types=1);

namespace Drupal\bb_preview;

use Drupal\Core\Session\AccountInterface;
use Drupal\bb_addon\LinkAnswerGateInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_inbox\Entity\BbInboxMessageInterface;
use Drupal\bb_preview\Controller\PreviewGateController;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Sends a link answer on the preview zone through the gate.
 */
final class GateEntry implements LinkAnswerGateInterface {

  /**
   * How long the entry token lasts: one redirect.
   */
  private const TOKEN_TTL = 120;

  public function __construct(
    private readonly PreviewSettings $settings,
    private readonly PreviewHosts $hosts,
    private readonly GateToken $tokens,
    private readonly RequestStack $requestStack,
    private readonly AccountInterface $currentUser,
    private readonly PreviewNames $names,
  ) {}

  /**
   * The gate entry for a preview answer: a host-bound token and the path.
   *
   * The path is the one the visitor was on when the gate sent them back in,
   * else the answer's own; credentials in the answer never reach the URL.
   * Any other answer is returned unchanged.
   */
  public function url(string $url, BbTicketInterface $ticket, string $key, BbInboxMessageInterface $message): string {
    $parts = parse_url($url);
    $host = strtolower((string) ($parts['host'] ?? ''));
    if (!$this->settings->isPreviewHost($host) || !$this->isAssignedToTicket($host, $ticket)) {
      return $url;
    }
    $this->hosts->setEntry($host, (string) $ticket->uuid(), $key, $message->payload());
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
   * Whether the server assigned this host to the ticket, for any of its links.
   *
   * A runner answers with any URL; only a host bound to this ticket and its
   * conductor gets a token, whatever link or service it was assigned for.
   */
  private function isAssignedToTicket(string $host, BbTicketInterface $ticket): bool {
    $conductor = $ticket->getConductor();
    if ($conductor === NULL) {
      return FALSE;
    }
    $label = substr($host, 0, -strlen('.' . $this->settings->domain()));
    try {
      return $this->names->ticketForLabel($conductor, $label)?->id() === $ticket->id();
    }
    catch (\LengthException) {
      return FALSE;
    }
  }

}
