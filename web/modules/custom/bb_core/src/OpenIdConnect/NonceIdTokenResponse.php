<?php

declare(strict_types=1);

namespace Drupal\bb_core\OpenIdConnect;

use Drupal\simple_oauth\OpenIdConnect\OpenIdConnectIdTokenResponse;
use Lcobucci\JWT\Builder;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\UserEntityInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The ID token response, with the nonce of the authorize request.
 */
final class NonceIdTokenResponse extends OpenIdConnectIdTokenResponse {

  /**
   * The nonce store.
   */
  private OidcNonce $nonce;

  /**
   * The request stack.
   */
  private RequestStack $requestStack;

  /**
   * Sets the services the nonce lookup needs.
   */
  public function setNonceSource(OidcNonce $nonce, RequestStack $request_stack): void {
    $this->nonce = $nonce;
    $this->requestStack = $request_stack;
  }

  /**
   * {@inheritdoc}
   */
  protected function getBuilder(AccessTokenEntityInterface $accessToken, UserEntityInterface $userEntity): Builder {
    $builder = parent::getBuilder($accessToken, $userEntity);
    $verifier = $this->requestStack->getCurrentRequest()?->request->get('code_verifier');
    $nonce = is_string($verifier) && $verifier !== '' ? $this->nonce->take($verifier) : NULL;
    return $nonce === NULL ? $builder : $builder->withClaim('nonce', $nonce);
  }

}
