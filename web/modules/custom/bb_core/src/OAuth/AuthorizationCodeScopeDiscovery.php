<?php

declare(strict_types=1);

namespace Drupal\bb_core\OAuth;

use Drupal\simple_oauth\Oauth2ScopeProviderInterface;
use Drupal\simple_oauth_server_metadata\Service\ScopeDiscoveryService;

/**
 * Advertises only the OAuth scopes a browser sign-in can be granted.
 *
 * Discovery lists every scope entity, including the `client_credentials`-only
 * permission ceilings under `bb:session`. A dynamically registered client that
 * requests the whole list then fails authorize with `invalid_scope`.
 */
final class AuthorizationCodeScopeDiscovery extends ScopeDiscoveryService {

  /**
   * Wraps the discovery service; the parent constructor is not needed.
   */
  public function __construct(
    private readonly ScopeDiscoveryService $inner,
    private readonly Oauth2ScopeProviderInterface $scopes,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getScopesSupported(): array {
    $withoutSignIn = [];
    try {
      foreach ($this->scopes->loadMultiple() as $scope) {
        if (!$scope->isGrantTypeEnabled('authorization_code')) {
          $withoutSignIn[] = $scope->getName();
        }
      }
    }
    catch (\Exception) {
      // The inner service already logged it and listed no OAuth scope.
    }
    return array_values(array_diff($this->inner->getScopesSupported(), $withoutSignIn));
  }

}
