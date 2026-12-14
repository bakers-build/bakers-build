<?php

declare(strict_types=1);

namespace Drupal\bb_core\EventSubscriber;

use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Drupal\Core\EventSubscriber\AuthenticationSubscriber;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Session\SessionConfigurationInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Ignores HTTP Basic credentials that match no account where they cannot apply.
 *
 * A protecting proxy (frp previews) forwards its own Authorization header.
 * Core would let it hide the session cookie and deny every cookie-only route,
 * which r4032login turns into an endless redirect to /user/login. Valid
 * credentials and routes that list basic_auth keep core's behavior.
 */
final class ForwardedBasicAuthSubscriber extends AuthenticationSubscriber {

  public function __construct(
    AuthenticationProviderInterface $authentication_provider,
    AccountProxyInterface $account_proxy,
    protected SessionConfigurationInterface $sessionConfiguration,
  ) {
    parent::__construct($authentication_provider, $account_proxy);
  }

  /**
   * {@inheritdoc}
   */
  public function onKernelRequestAuthenticate(RequestEvent $event): void {
    parent::onKernelRequestAuthenticate($event);
    if ($this->hasRejectedCredentials($event) && $this->sessionConfiguration->hasSession($event->getRequest())) {
      $this->ignoreBasicCredentials($event);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function onKernelRequestFilterProvider(RequestEvent $event): void {
    if (isset($this->filter) && $this->hasRejectedCredentials($event) && !$this->filter->appliesToRoutedRequest($event->getRequest(), TRUE)) {
      $this->ignoreBasicCredentials($event);
    }
    parent::onKernelRequestFilterProvider($event);
  }

  /**
   * Whether the main request carries Basic credentials no account accepted.
   */
  private function hasRejectedCredentials(RequestEvent $event): bool {
    return $event->isMainRequest() && $event->getRequest()->headers->has('PHP_AUTH_USER') && $this->accountProxy->isAnonymous();
  }

  /**
   * Drops the Basic credentials and authenticates the request without them.
   */
  private function ignoreBasicCredentials(RequestEvent $event): void {
    $request = $event->getRequest();
    foreach (['PHP_AUTH_USER', 'PHP_AUTH_PW', 'Authorization'] as $header) {
      $request->headers->remove($header);
    }
    foreach (['PHP_AUTH_USER', 'PHP_AUTH_PW', 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
      $request->server->remove($key);
    }
    $this->accountProxy->setAccount(new AnonymousUserSession());
    parent::onKernelRequestAuthenticate($event);
  }

}
