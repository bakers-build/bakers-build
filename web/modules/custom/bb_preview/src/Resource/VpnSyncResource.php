<?php

declare(strict_types=1);

namespace Drupal\bb_preview\Resource;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Access\VpnMembers;
use Drupal\bb_core\Access\VpnNetwork;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_inbox\Resource\PlainResourceTrait;
use Drupal\jsonapi\ResourceResponse;
use Drupal\jsonapi_resources\Resource\ResourceBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Route;

/**
 * The access data of a workspace's own private network, for its policy sync.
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
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getRouteResourceTypes(Route $route, string $route_name): array {
    return [self::plainResourceType(self::TYPE, self::FIELDS)];
  }

  /**
   * Handles the sync POST: `{workspace}`, the workspace's slug.
   */
  public function process(Request $request): ResourceResponse {
    $slug = $this->requestAttributes($request)['workspace'] ?? NULL;
    $found = is_string($slug) && $slug !== ''
      ? $this->entityTypeManager->getStorage('bb_workspace')->loadByProperties(['slug' => $slug])
      : [];
    $workspace = reset($found);
    $members = $workspace instanceof BbWorkspaceInterface ? $this->members->uuids($workspace) : [];
    // One answer for both, so a stranger learns no workspace name.
    if (!$workspace instanceof BbWorkspaceInterface || !isset($members[(int) $this->currentUser->id()])) {
      throw new AccessDeniedHttpException('Only active members of the workspace read its private network.');
    }
    return $this->plainResponse($request, self::plainResourceType(self::TYPE, self::FIELDS), (string) $workspace->uuid(), [
      'login_server' => $workspace->get('vpn_login_server')->value ?: NULL,
      'machines' => $this->network->machines($workspace, $this->currentUser),
      'members' => array_values($members),
    ]);
  }

}
