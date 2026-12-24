<?php

declare(strict_types=1);

namespace Drupal\bb_core\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\bb_core\Access\VpnSharing;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Install\VpnConsumer;
use Drupal\simple_oauth\Authentication\TokenAuthUserInterface;

/**
 * Keeps a workspace's sign-in client and attachments true to its login server.
 */
final class VpnConsumerHooks {

  public function __construct(
    private readonly VpnSharing $sharing,
  ) {}

  /**
   * Ends the client when its login server changed; attached ones follow.
   */
  #[Hook('bb_workspace_update')]
  public function workspaceUpdate(BbWorkspaceInterface $workspace): void {
    $original = $workspace->getOriginal();
    if ($original !== NULL && $original->get('vpn_login_server')->value !== $workspace->get('vpn_login_server')->value) {
      VpnConsumer::revoke($workspace);
      foreach ($this->sharing->attached($workspace) as $attached) {
        $attached->set('vpn_login_server', $workspace->get('vpn_login_server')->value)->save();
      }
    }
  }

  /**
   * Ends the client and the shared network with its workspace.
   */
  #[Hook('bb_workspace_delete')]
  public function workspaceDelete(BbWorkspaceInterface $workspace): void {
    VpnConsumer::revoke($workspace);
    array_map($this->sharing->detach(...), $this->sharing->attached($workspace));
  }

  /**
   * Names the person by UUID in the userinfo, as in the ID token.
   *
   * @param array<string, mixed> $claims
   *   The claims to alter.
   * @param array<string, mixed> $context
   *   The account the claims describe, as `account`.
   */
  #[Hook('simple_oauth_oidc_claims_alter')]
  public function claimsAlter(array &$claims, array $context): void {
    $account = $context['account'];
    if ($account instanceof TokenAuthUserInterface
      && VpnConsumer::workspaceUuid((string) $account->getConsumer()->get('client_id')->value) !== NULL) {
      $claims['sub'] = $account->getSubject()->uuid();
    }
  }

}
