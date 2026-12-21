<?php

declare(strict_types=1);

namespace Drupal\bb_core\Install;

use Drupal\Core\Entity\ContentEntityInterface;

/**
 * The confidential `headscale` OAuth consumer.
 *
 * Signs people in to the private network through bakers.
 *
 * Headscale is first-party, so it gets no consent screen; it only needs the
 * OpenID identity (`openid profile email`), so it carries no bakers scope,
 * no refresh grant and a short access token.
 */
final class VpnConsumer {

  /**
   * The consumer's client id, as Headscale's config names it.
   */
  public const CLIENT_ID = 'headscale';

  /**
   * Access-token lifetime in seconds.
   */
  public const ACCESS_TOKEN_EXPIRATION = 300;

  /**
   * This class is a namespaced function, not an object.
   */
  private function __construct() {}

  /**
   * Creates the consumer, or updates it to this domain and secret.
   */
  public static function ensure(string $domain, string $secret): void {
    $storage = \Drupal::entityTypeManager()->getStorage('consumer');
    $found = $storage->loadByProperties(['client_id' => self::CLIENT_ID]);
    $consumer = reset($found) ?: $storage->create([
      'client_id' => self::CLIENT_ID,
      'label' => 'Private network (Headscale)',
      'is_default' => FALSE,
    ]);
    assert($consumer instanceof ContentEntityInterface);
    $consumer->set('secret', $secret);
    $consumer->set('confidential', TRUE);
    $consumer->set('pkce', TRUE);
    $consumer->set('grant_types', ['authorization_code']);
    $consumer->set('access_token_expiration', self::ACCESS_TOKEN_EXPIRATION);
    $consumer->set('redirect', "https://$domain/oidc/callback");
    $consumer->set('automatic_authorization', TRUE);
    $consumer->save();
  }

}
