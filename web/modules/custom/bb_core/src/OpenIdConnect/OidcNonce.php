<?php

declare(strict_types=1);

namespace Drupal\bb_core\OpenIdConnect;

use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Carries an OIDC nonce from the authorize request into the ID token.
 *
 * Simple OAuth drops the nonce, and clients such as Headscale refuse an ID
 * token without it. The nonce is kept under the request's PKCE code challenge,
 * which the token request proves with its code verifier.
 *
 * shortcut: only PKCE (S256) requests carry a nonce; drop this class once
 * simple_oauth implements the nonce itself.
 */
final class OidcNonce implements EventSubscriberInterface {

  /**
   * How long an authorize request's nonce waits for its code exchange.
   */
  private const TTL = 600;

  public function __construct(
    private readonly KeyValueExpirableFactoryInterface $keyValue,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After routing (32), so the route name is known.
    return [KernelEvents::REQUEST => ['onRequest', 0]];
  }

  /**
   * Remembers the nonce of a signed-in person's authorize request.
   *
   * Anonymous requests are only redirected to the login, which comes back
   * with the same query; skipping them keeps the store closed to strangers.
   */
  public function onRequest(RequestEvent $event): void {
    $request = $event->getRequest();
    if ($request->attributes->get('_route') !== 'oauth2_token.authorize'
      || $this->currentUser->isAnonymous()) {
      return;
    }
    $nonce = $request->query->get('nonce');
    $challenge = $request->query->get('code_challenge');
    if (!is_string($nonce) || $nonce === '' || strlen($nonce) > 255
      || !is_string($challenge) || !preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge)
      || $request->query->get('code_challenge_method') !== 'S256') {
      return;
    }
    $this->store()->setWithExpire($challenge, $nonce, self::TTL);
  }

  /**
   * The nonce of the authorize request this code verifier belongs to, once.
   */
  public function take(string $verifier): ?string {
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, TRUE)), '+/', '-_'), '=');
    $nonce = $this->store()->get($challenge);
    $this->store()->delete($challenge);
    return is_string($nonce) ? $nonce : NULL;
  }

  /**
   * The expiring store of pending nonces.
   */
  private function store(): KeyValueStoreExpirableInterface {
    return $this->keyValue->get('bb_core.oidc_nonce');
  }

}
