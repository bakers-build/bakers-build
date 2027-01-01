<?php

declare(strict_types=1);

namespace Drupal\bb_preview;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\bb_core\Conductor\ConductorActivity;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * Preview host names the server assigns, and the conductor tokens frpc sends.
 */
final class PreviewNames {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * The assigned DNS label of a ticket's link on a conductor.
   */
  public function assigned(BbConductorInterface $conductor, BbTicketInterface $ticket, string $key): string {
    return self::label($ticket->getIdentifier(), (string) $conductor->uuid(), (string) $ticket->uuid(), $key);
  }

  /**
   * Builds `<ticket>-<key>-<hash>`; the hash binds conductor, ticket and key.
   *
   * @throws \LengthException
   *   When the label exceeds the 63 bytes of a DNS label.
   */
  public static function label(string $identifier, string $conductorUuid, string $ticketUuid, string $key): string {
    $key = str_replace('_', '-', strtolower($key));
    $mac = hash_hmac('sha256', "$conductorUuid|$ticketUuid|$key", Settings::getHashSalt() . 'bakers_preview_name', TRUE);
    $label = strtolower($identifier) . "-$key-" . self::base32(substr($mac, 0, 5));
    if (strlen($label) > 63) {
      throw new \LengthException("The preview name $label is longer than 63 bytes.");
    }
    return $label;
  }

  /**
   * The ticket with that identifier, in any case, if any.
   */
  public function ticket(string $identifier): ?BbTicketInterface {
    $tickets = $this->entityTypeManager->getStorage('bb_ticket')->loadByProperties(['identifier' => strtoupper($identifier)]);
    $ticket = reset($tickets);
    return $ticket instanceof BbTicketInterface ? $ticket : NULL;
  }

  /**
   * The ticket whose assigned name on this conductor the label is, if any.
   */
  public function ticketForLabel(BbConductorInterface $conductor, string $label): ?BbTicketInterface {
    if (!preg_match('/^(.+?-\d+)-([a-z0-9-]+)-[a-z2-7]{8}$/', $label, $match)) {
      return NULL;
    }
    $ticket = $this->ticket($match[1]);
    if ($ticket === NULL || $ticket->getConductor()?->id() !== $conductor->id()) {
      return NULL;
    }
    return hash_equals($this->assigned($conductor, $ticket, $match[2]), $label) ? $ticket : NULL;
  }

  /**
   * Issues a new token, replacing any earlier one; shown once, stored hashed.
   */
  public function issueToken(BbConductorInterface $conductor): string {
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $conductor->set('preview_token', hash('sha256', $token));
    ConductorActivity::saveKeepingStored($conductor);
    return $token;
  }

  /**
   * Revokes the conductor's token.
   */
  public function revokeToken(BbConductorInterface $conductor): void {
    $conductor->set('preview_token', NULL);
    ConductorActivity::saveKeepingStored($conductor);
  }

  /**
   * The active conductor holding this token, if any.
   */
  public function conductorForToken(string $token): ?BbConductorInterface {
    if ($token === '') {
      return NULL;
    }
    $conductors = $this->entityTypeManager->getStorage('bb_conductor')->loadByProperties([
      'preview_token' => hash('sha256', $token),
    ]);
    $conductor = reset($conductors);
    return $conductor instanceof BbConductorInterface && $conductor->isActive() ? $conductor : NULL;
  }

  /**
   * Whether the conductor is active and still holds a token.
   */
  public function isServing(string $conductorUuid): bool {
    $conductors = $this->entityTypeManager->getStorage('bb_conductor')->loadByProperties(['uuid' => $conductorUuid]);
    $conductor = reset($conductors);
    return $conductor instanceof BbConductorInterface && $conductor->isActive() && !$conductor->get('preview_token')->isEmpty();
  }

  /**
   * RFC 4648 base32, lowercase, without padding.
   */
  private static function base32(string $bytes): string {
    $bits = '';
    foreach (str_split($bytes) as $byte) {
      $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
      $out .= 'abcdefghijklmnopqrstuvwxyz234567'[(int) bindec(str_pad($chunk, 5, '0'))];
    }
    return $out;
  }

}
