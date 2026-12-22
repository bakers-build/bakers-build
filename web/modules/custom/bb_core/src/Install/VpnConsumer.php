<?php

declare(strict_types=1);

namespace Drupal\bb_core\Install;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;

/**
 * The confidential OAuth consumers that sign people in to a private network.
 *
 * One `headscale` client for the Headscale beside this server, and one per
 * workspace that names its own login server.
 *
 * Headscale is first-party, so it gets no consent screen; it only needs the
 * OpenID identity, so it gets no other scope (VpnMembersOnly refuses it), no
 * refresh grant and a short access token.
 */
final class VpnConsumer {

  /**
   * The consumer's client id, as Headscale's config names it.
   */
  public const CLIENT_ID = 'headscale';

  /**
   * The only scopes it may ask for.
   */
  public const SCOPES = ['openid', 'profile', 'email'];

  /**
   * Access-token lifetime in seconds.
   */
  public const ACCESS_TOKEN_EXPIRATION = 300;

  /**
   * This class is a namespaced function, not an object.
   */
  private function __construct() {}

  /**
   * Creates the server's own consumer, or updates it to this domain and secret.
   */
  public static function ensure(string $domain, string $secret): void {
    self::write(self::CLIENT_ID, 'Private network (Headscale)', "https://$domain", $secret);
  }

  /**
   * Creates the workspace's consumer, or replaces its secret.
   *
   * @return string
   *   The new secret. Only its hash is stored, so this is the one time to
   *   show it.
   *
   * @throws \LogicException
   *   When the workspace names no login server.
   */
  public static function issue(BbWorkspaceInterface $workspace): string {
    $login_server = (string) $workspace->get('vpn_login_server')->value;
    if ($login_server === '') {
      throw new \LogicException('The workspace names no VPN login server.');
    }
    $secret = Crypt::randomBytesBase64(32);
    self::write(self::clientId($workspace), 'Private network of ' . $workspace->label(), $login_server, $secret);
    return $secret;
  }

  /**
   * Deletes the workspace's consumer, if it has one.
   */
  public static function revoke(BbWorkspaceInterface $workspace): void {
    self::ofWorkspace($workspace)?->delete();
  }

  /**
   * The workspace's consumer, or NULL.
   */
  public static function ofWorkspace(BbWorkspaceInterface $workspace): ?ContentEntityInterface {
    return self::load(self::clientId($workspace));
  }

  /**
   * The workspace a client id signs people in to, or NULL for other clients.
   */
  public static function workspaceUuid(string $client_id): ?string {
    $prefix = self::CLIENT_ID . '-';
    return str_starts_with($client_id, $prefix) ? substr($client_id, strlen($prefix)) : NULL;
  }

  /**
   * The stored id of a requested private network client, or NULL for others.
   *
   * The database may match a client id written another way (case, trailing
   * spaces), so the stored one decides, as it does for the sign-in itself.
   */
  public static function requestedClientId(string $client_id): ?string {
    $stored = (string) self::load($client_id)?->get('client_id')->value;
    return $stored === self::CLIENT_ID || self::workspaceUuid($stored) !== NULL ? $stored : NULL;
  }

  /**
   * The client id of a workspace's consumer.
   */
  private static function clientId(BbWorkspaceInterface $workspace): string {
    return self::CLIENT_ID . '-' . $workspace->uuid();
  }

  /**
   * Loads a consumer by client id.
   */
  private static function load(string $client_id): ?ContentEntityInterface {
    // Simple OAuth, which brings the consumers, is optional for bb_core.
    if (!\Drupal::entityTypeManager()->hasDefinition('consumer')) {
      return NULL;
    }
    $found = \Drupal::entityTypeManager()->getStorage('consumer')->loadByProperties(['client_id' => $client_id]);
    $consumer = reset($found);
    return $consumer instanceof ContentEntityInterface ? $consumer : NULL;
  }

  /**
   * Writes one consumer for the Headscale at a login server.
   */
  private static function write(string $client_id, string $label, string $login_server, string $secret): void {
    $consumer = self::load($client_id) ?? \Drupal::entityTypeManager()->getStorage('consumer')->create([
      'client_id' => $client_id,
      'label' => $label,
      'is_default' => FALSE,
    ]);
    assert($consumer instanceof ContentEntityInterface);
    $consumer->set('secret', $secret);
    $consumer->set('confidential', TRUE);
    $consumer->set('pkce', TRUE);
    $consumer->set('grant_types', ['authorization_code']);
    $consumer->set('access_token_expiration', self::ACCESS_TOKEN_EXPIRATION);
    $consumer->set('redirect', $login_server . '/oidc/callback');
    $consumer->set('automatic_authorization', TRUE);
    $consumer->save();
  }

}
