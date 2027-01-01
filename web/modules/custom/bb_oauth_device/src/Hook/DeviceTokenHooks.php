<?php

declare(strict_types=1);

namespace Drupal\bb_oauth_device\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\bb_oauth_device\Repositories\DeviceCodeRepository;
use Drupal\simple_oauth\Entity\Oauth2TokenInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Keeps a confirmed device on its tokens, from the sign-in over each renewal.
 */
final class DeviceTokenHooks {

  /**
   * The grant type of a device sign-in, as the client sends it.
   */
  private const GRANT = 'urn:ietf:params:oauth:grant-type:device_code';

  /**
   * The request attribute holding the device whose tokens are being issued.
   */
  private const ATTRIBUTE = '_bb_oauth_device';

  public function __construct(
    private readonly RequestStack $requestStack,
    #[Autowire(service: 'bb_oauth_device.repositories.device_code')]
    private readonly DeviceCodeRepository $deviceCodes,
    private readonly UuidInterface $uuid,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_presave() for oauth2_token.
   *
   * A renewal revokes the old tokens, then saves the new pair in the same
   * request, so the revoked token says which device the new ones belong to.
   */
  #[Hook('oauth2_token_presave')]
  public function tokenPresave(Oauth2TokenInterface $token): void {
    $request = $this->requestStack->getCurrentRequest();
    if ($request === NULL) {
      return;
    }
    if (!$token->isNew()) {
      if ($token->isRevoked() && !$token->get('bb_device_id')->isEmpty()) {
        $request->attributes->set(self::ATTRIBUTE, [
          'bb_device_id' => $token->get('bb_device_id')->value,
          'bb_device_name' => $token->get('bb_device_name')->value,
          'bb_device_signed_in' => $token->get('bb_device_signed_in')->value,
        ]);
      }
      return;
    }
    $device = $request->attributes->get(self::ATTRIBUTE) ?? $this->confirmedDevice($request);
    foreach ($device ?? [] as $field => $value) {
      $token->set($field, $value);
    }
  }

  /**
   * The device a device-code request signs in; the code outlives its tokens.
   *
   * @return array<string, mixed>|null
   *   The token's device fields, or NULL for any other request.
   */
  private function confirmedDevice(Request $request): ?array {
    if ($request->request->get('grant_type') !== self::GRANT) {
      return NULL;
    }
    // The grant trims the code before it redeems it.
    $code = $this->deviceCodes->getDeviceCodeEntityByDeviceCode(trim((string) $request->request->get('device_code')));
    if ($code === NULL) {
      return NULL;
    }
    $device = [
      'bb_device_id' => $this->uuid->generate(),
      'bb_device_name' => $code->getMachineLabel(),
      'bb_device_signed_in' => $this->time->getCurrentTime(),
    ];
    $request->attributes->set(self::ATTRIBUTE, $device);
    return $device;
  }

}
