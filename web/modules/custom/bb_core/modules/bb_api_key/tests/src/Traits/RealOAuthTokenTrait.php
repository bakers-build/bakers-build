<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Traits;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Url;
use Drupal\Tests\simple_oauth\Functional\SimpleOauthTestTrait;
use Symfony\Component\HttpFoundation\Request;

/**
 * Real access tokens, minted over HTTP as a client does with its key.
 */
trait RealOAuthTokenTrait {

  use SimpleOauthTestTrait;

  /**
   * Generates real RSA keys and points simple_oauth at them.
   *
   * Required to mint a genuine, verifiable access token through a real HTTP
   * round trip to `/oauth/token` rather than a mocked inner provider.
   */
  protected function enableRealTokenSigning(): void {
    mkdir($this->siteDirectory . '/keys', 0775, TRUE);
    $public = $this->siteDirectory . '/keys/public.key';
    $private = $this->siteDirectory . '/keys/private.key';
    file_put_contents($public, $this->publicKey);
    file_put_contents($private, $this->privateKey);
    chmod($public, 0660);
    chmod($private, 0660);
    $this->config('simple_oauth.settings')
      ->set('public_key', $public)
      ->set('private_key', $private)
      ->save();
  }

  /**
   * Mints a real access token for a consumer through a real HTTP POST.
   */
  protected function mintRealAccessToken(string $clientId, string $secret): string {
    $request = Request::create(Url::fromRoute('oauth2_token.token')->toString(), 'POST', [
      'grant_type' => 'client_credentials',
      'client_id' => $clientId,
      'client_secret' => $secret,
    ]);
    $response = $this->container->get('http_kernel')->handle($request);
    self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $decoded = Json::decode((string) $response->getContent());
    self::assertIsString($decoded['access_token'] ?? NULL);
    return $decoded['access_token'];
  }

}
