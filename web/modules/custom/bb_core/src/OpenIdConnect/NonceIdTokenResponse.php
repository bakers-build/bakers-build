<?php

declare(strict_types=1);

namespace Drupal\bb_core\OpenIdConnect;

use Drupal\bb_core\Install\VpnConsumer;
use Drupal\simple_oauth\Entities\UserEntityWithClaims;
use Drupal\simple_oauth\OpenIdConnect\OpenIdConnectIdTokenResponse;
use Drupal\user\Entity\User;
use Lcobucci\JWT\Builder;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\UserEntityInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The ID token response, with the nonce of the authorize request.
 *
 * For a workspace's own Headscale the subject is the person's UUID.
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
    $uuid = VpnConsumer::workspaceUuid($accessToken->getClient()->getIdentifier()) === NULL
      ? NULL
      : User::load($userEntity->getIdentifier())?->uuid();
    if ($uuid && $userEntity instanceof UserEntityWithClaims) {
      // The parent copies the subject from these claims after this method.
      $userEntity->setClaims(['sub' => $uuid] + $userEntity->getClaims());
    }
    $builder = parent::getBuilder($accessToken, $userEntity);
    $verifier = $this->requestStack->getCurrentRequest()?->request->get('code_verifier');
    $nonce = is_string($verifier) && $verifier !== '' ? $this->nonce->take($verifier) : NULL;
    return $nonce === NULL ? $builder : $builder->withClaim('nonce', $nonce);
  }

}
