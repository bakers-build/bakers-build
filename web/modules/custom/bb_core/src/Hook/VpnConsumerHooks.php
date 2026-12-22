<?php

declare(strict_types=1);

namespace Drupal\bb_core\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Install\VpnConsumer;
use Drupal\simple_oauth\Authentication\TokenAuthUserInterface;

/**
 * Keeps a workspace's sign-in client true to its login server and members.
 */
final class VpnConsumerHooks {

  /**
   * Ends the client when its login server changed.
   */
  #[Hook('bb_workspace_update')]
  public function workspaceUpdate(BbWorkspaceInterface $workspace): void {
    $original = $workspace->getOriginal();
    if ($original !== NULL && $original->get('vpn_login_server')->value !== $workspace->get('vpn_login_server')->value) {
      VpnConsumer::revoke($workspace);
    }
  }

  /**
   * Ends the client with its workspace.
   */
  #[Hook('bb_workspace_delete')]
  public function workspaceDelete(BbWorkspaceInterface $workspace): void {
    VpnConsumer::revoke($workspace);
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
