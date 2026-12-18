<?php

declare(strict_types=1);

namespace Drupal\bb_addon\Preview;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Site\Settings;

/**
 * A signed `{host, user, expiry, purpose}`: the entry token or the gate cookie.
 */
final class GateToken {

  /**
   * The purpose of the short-lived token the link entry point hands out.
   */
  public const ENTRY = 'entry';

  /**
   * The purpose of the gate cookie.
   */
  public const COOKIE = 'cookie';

  public function __construct(
    private readonly TimeInterface $time,
  ) {}

  /**
   * Signs a token for one user on one host, valid for $ttl seconds.
   */
  public function mint(string $host, int $uid, int $ttl, string $purpose): string {
    $payload = self::encode((string) json_encode([
      'h' => strtolower($host),
      'u' => $uid,
      'e' => $this->time->getCurrentTime() + $ttl,
      'p' => $purpose,
    ]));
    return $payload . '.' . self::encode(self::mac($payload));
  }

  /**
   * The user of a valid, unexpired token for this host and purpose, else NULL.
   */
  public function verify(string $token, string $host, string $purpose): ?int {
    [$payload, $signature] = explode('.', $token, 2) + ['', ''];
    if ($payload === '' || !hash_equals(self::encode(self::mac($payload)), $signature)) {
      return NULL;
    }
    $data = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), TRUE), TRUE);
    if (!is_array($data) || ($data['h'] ?? NULL) !== strtolower($host) || ($data['p'] ?? NULL) !== $purpose || !is_int($data['u'] ?? NULL) || !is_int($data['e'] ?? NULL)) {
      return NULL;
    }
    return $data['e'] > $this->time->getCurrentTime() ? $data['u'] : NULL;
  }

  /**
   * The signature, keyed by the site's hash salt.
   */
  private static function mac(string $payload): string {
    return hash_hmac('sha256', $payload, Settings::getHashSalt() . 'bakers_preview_gate', TRUE);
  }

  /**
   * Base64url without padding.
   */
  private static function encode(string $bytes): string {
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
  }

}
