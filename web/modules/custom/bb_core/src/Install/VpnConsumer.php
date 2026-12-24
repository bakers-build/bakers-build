<?php

declare(strict_types=1);

namespace Drupal\bb_core\Install;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;

/**
 * The confidential OAuth consumers that sign people in to a private network.
 *
 * One per workspace that names its own login server.
 *
 * Headscale is first-party, so it gets no consent screen; it only needs the
 * OpenID identity, so it gets no other scope (VpnMembersOnly refuses it), no
 * refresh grant and a short access token.
 */
final class VpnConsumer {

  /**
   * What a consumer's client id starts with; the workspace's UUID follows.
   */
  private const PREFIX = 'headscale-';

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
   * Creates the workspace's consumer, or replaces its secret.
   *
   * @return string
   *   The new secret. Only its hash is stored, so this is the one time to
   *   show it.
   *
   * @throws \LogicException
   *   When the workspace names no login server, or uses another one's network.
   */
  public static function issue(BbWorkspaceInterface $workspace): string {
    $login_server = (string) $workspace->get('vpn_login_server')->value;
    if ($login_server === '') {
      throw new \LogicException('The workspace names no VPN login server.');
    }
    if (!$workspace->get('vpn_network')->isEmpty()) {
      throw new \LogicException('Members of an attached workspace sign in through the client of the network\'s owner.');
    }
    $secret = Crypt::randomBytesBase64(32);
    $consumer = self::ofWorkspace($workspace) ?? \Drupal::entityTypeManager()->getStorage('consumer')->create([
      'client_id' => self::clientId($workspace),
      'label' => 'Private network of ' . $workspace->label(),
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
    return str_starts_with($client_id, self::PREFIX) ? substr($client_id, strlen(self::PREFIX)) : NULL;
  }

  /**
   * The workspace a requested client id signs people in to, or NULL for others.
   *
   * The database may match a client id written another way (case, trailing
   * spaces), so the stored one decides, as it does for the sign-in itself.
   */
  public static function requestedWorkspaceUuid(string $client_id): ?string {
    return self::workspaceUuid((string) self::load($client_id)?->get('client_id')->value);
  }

  /**
   * The client id of a workspace's consumer.
   */
  private static function clientId(BbWorkspaceInterface $workspace): string {
    return self::PREFIX . $workspace->uuid();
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

}
