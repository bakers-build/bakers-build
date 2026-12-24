<?php

declare(strict_types=1);

namespace Drupal\bb_preview\Resource;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Access\VpnMembers;
use Drupal\bb_core\Access\VpnNetwork;
use Drupal\bb_core\Access\VpnSharing;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_inbox\Resource\PlainResourceTrait;
use Drupal\jsonapi\ResourceResponse;
use Drupal\jsonapi_resources\Resource\ResourceBase;
use Drupal\og\OgMembershipInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Route;

/**
 * The access data of a workspace's private network, for its policy sync.
 *
 * With attached workspaces it holds their machines and members too, so only the
 * account the owner named reads it. A narrower answer for others would make a
 * sync that runs as one of them delete devices.
 */
final class VpnSyncResource extends ResourceBase implements ContainerInjectionInterface {

  use PlainResourceTrait;

  private const TYPE = 'bb_vpn_sync';

  private const FIELDS = ['login_server', 'machines', 'members'];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountInterface $currentUser,
    private readonly VpnNetwork $network,
    private readonly VpnMembers $members,
    private readonly VpnSharing $sharing,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('current_user'),
      $container->get(VpnNetwork::class),
      $container->get(VpnMembers::class),
      $container->get(VpnSharing::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getRouteResourceTypes(Route $route, string $route_name): array {
    return [self::plainResourceType(self::TYPE, self::FIELDS)];
  }

  /**
   * Handles the sync POST: `{workspace}`, the UUID an earlier answer had as id.
   *
   * Without it the answer is of the account's one workspace that names a login
   * server.
   */
  public function process(Request $request): ResourceResponse {
    $uuid = $this->requestAttributes($request)['workspace'] ?? NULL;
    $found = is_string($uuid) ? $this->entityTypeManager->getStorage('bb_workspace')->loadByProperties(['uuid' => $uuid]) : [];
    $workspace = $uuid === NULL ? $this->onlyWorkspace() : reset($found);
    $uid = (int) $this->currentUser->id();
    // One answer for all, so a stranger learns no workspace name.
    if (!$workspace instanceof BbWorkspaceInterface || !$workspace->get('vpn_network')->isEmpty()
      || !isset($this->members->ofWorkspace($workspace)[$uid])) {
      throw new AccessDeniedHttpException('Only active members of the workspace read its private network.');
    }
    if ($this->sharing->attached($workspace) !== [] && (int) $workspace->get('vpn_sync_account')->target_id !== $uid) {
      throw new AccessDeniedHttpException('This private network is shared: only the sync account chosen in the workspace settings reads it.');
    }
    return $this->plainResponse($request, self::plainResourceType(self::TYPE, self::FIELDS), (string) $workspace->uuid(), [
      'login_server' => $workspace->get('vpn_login_server')->value ?: NULL,
      'machines' => $this->network->machines($workspace, $this->currentUser),
      'members' => array_values($this->members->uuids($workspace)),
    ]);
  }

  /**
   * The one workspace of the account that names a login server of its own.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\ConflictHttpException
   *   When none or several do; the message names them.
   */
  private function onlyWorkspace(): BbWorkspaceInterface {
    $memberships = $this->entityTypeManager->getStorage('og_membership')->loadByProperties([
      'entity_type' => 'bb_workspace',
      'uid' => $this->currentUser->id(),
      'state' => OgMembershipInterface::STATE_ACTIVE,
    ]);
    $found = [];
    foreach ($memberships as $membership) {
      assert($membership instanceof OgMembershipInterface);
      $workspace = $membership->getGroup();
      if ($workspace instanceof BbWorkspaceInterface && !$workspace->get('vpn_login_server')->isEmpty() && $workspace->get('vpn_network')->isEmpty()) {
        $found[(int) $workspace->id()] = $workspace;
      }
    }
    if ($found === []) {
      throw new ConflictHttpException('No workspace of this account names a VPN login server. Enter it in the workspace settings first.');
    }
    if (count($found) > 1) {
      $names = implode(', ', array_map(static fn (BbWorkspaceInterface $workspace): string => (string) $workspace->label(), $found));
      throw new ConflictHttpException("Several workspaces of this account name a VPN login server: $names. Run the sync as an account that is in one of them only.");
    }
    return reset($found);
  }

}
