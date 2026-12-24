<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;

/**
 * Which workspaces share one private network, and how they agree to.
 *
 * One workspace owns the network; its sign-in client and its sync serve the
 * attached ones too. An attached workspace carries the owner in `vpn_network`
 * and a copy of its address in `vpn_login_server`.
 */
final class VpnSharing {

  /**
   * How long an invitation code works, in seconds.
   */
  private const INVITE_TTL = 86400;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly KeyValueExpirableFactoryInterface $keyValue,
  ) {}

  /**
   * The workspaces attached to a workspace's network.
   *
   * @return array<int, \Drupal\bb_core\Entity\BbWorkspaceInterface>
   *   The workspaces by entity id, without the owner.
   */
  public function attached(BbWorkspaceInterface $owner): array {
    $attached = [];
    foreach ($this->entityTypeManager->getStorage('bb_workspace')->loadByProperties(['vpn_network' => $owner->id()]) as $workspace) {
      if ($workspace instanceof BbWorkspaceInterface) {
        $attached[(int) $workspace->id()] = $workspace;
      }
    }
    return $attached;
  }

  /**
   * The workspace that owns the network of a workspace, often itself.
   */
  public function owner(BbWorkspaceInterface $workspace): BbWorkspaceInterface {
    $owner = $workspace->get('vpn_network')->entity;
    return $owner instanceof BbWorkspaceInterface ? $owner : $workspace;
  }

  /**
   * Creates a code that lets one other workspace attach, once.
   *
   * An unknown handle gets a code too, so nobody can probe for workspaces.
   *
   * @return string
   *   The code. Only its hash is stored, so this is the one time to show it.
   */
  public function invite(BbWorkspaceInterface $owner, string $slug): string {
    $code = Crypt::randomBytesBase64(32);
    $found = $this->entityTypeManager->getStorage('bb_workspace')->loadByProperties(['slug' => $slug]);
    $workspace = reset($found);
    if ($workspace instanceof BbWorkspaceInterface) {
      $this->invites()->setWithExpire(Crypt::hashBase64($code), [
        'owner' => (int) $owner->id(),
        'workspace' => (int) $workspace->id(),
      ], self::INVITE_TTL);
    }
    return $code;
  }

  /**
   * The workspace whose network a code opens to this workspace.
   *
   * @throws \DomainException
   *   When the code does not work for this workspace, or either of them cannot
   *   share a network now.
   */
  public function inviter(BbWorkspaceInterface $workspace, string $code): BbWorkspaceInterface {
    $invite = $this->invites()->get(Crypt::hashBase64($code));
    $owner = is_array($invite) && $invite['workspace'] === (int) $workspace->id()
      ? $this->entityTypeManager->getStorage('bb_workspace')->load($invite['owner'])
      : NULL;
    if (!$owner instanceof BbWorkspaceInterface
      || $owner->get('vpn_login_server')->isEmpty()
      || $owner->get('vpn_sync_account')->isEmpty()
      || !$owner->get('vpn_network')->isEmpty()) {
      throw new \DomainException('This code does not work. Ask for a new one.');
    }
    if (!$workspace->get('vpn_login_server')->isEmpty() || !$workspace->get('vpn_network')->isEmpty() || $this->attached($workspace) !== []) {
      throw new \DomainException('This workspace already has a private network.');
    }
    return $owner;
  }

  /**
   * Attaches a workspace to the network its code opens, and ends the code.
   *
   * @throws \DomainException
   *   As ::inviter().
   */
  public function attach(BbWorkspaceInterface $workspace, string $code): void {
    $owner = $this->inviter($workspace, $code);
    $this->invites()->delete(Crypt::hashBase64($code));
    $workspace->set('vpn_network', $owner->id())
      ->set('vpn_login_server', $owner->get('vpn_login_server')->value)
      ->save();
  }

  /**
   * Takes an attached workspace out of the network, and ends its open codes.
   *
   * Attaching again needs a new agreement, so no older code may survive.
   */
  public function detach(BbWorkspaceInterface $workspace): void {
    $invite = ['owner' => (int) $workspace->get('vpn_network')->target_id, 'workspace' => (int) $workspace->id()];
    $this->invites()->deleteMultiple(array_keys($this->invites()->getAll(), $invite, TRUE));
    $workspace->set('vpn_network', NULL)->set('vpn_login_server', NULL)->save();
  }

  /**
   * The expiring store of invitations, by the hash of their code.
   */
  private function invites(): KeyValueStoreExpirableInterface {
    return $this->keyValue->get('bb_core.vpn_invite');
  }

}
