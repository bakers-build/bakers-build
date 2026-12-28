<?php

declare(strict_types=1);

namespace Drupal\bb_preview\Resource;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Access\MachineVisibilityInterface;
use Drupal\bb_core\Access\WorkspaceResolverInterface;
use Drupal\bb_core\Conductor\ConductorRegistrar;
use Drupal\bb_core\Conductor\MachineConnectionUrl;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_inbox\Resource\PlainResourceTrait;
use Drupal\jsonapi\ResourceResponse;
use Drupal\jsonapi_resources\Resource\ResourceBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * A runner's VPN login server (its workspace's, or NULL) and machine UUID.
 *
 * The UUID is what the machine's own network tag carries; `may_join` is FALSE
 * while the owner of a person's machine did not opt in; `ssh_user` is the local
 * user SSH signs in as there; `host` is the machine's name in that network, or
 * NULL when its host key gives no valid one. No secret: bakers holds no key to
 * that network.
 */
final class VpnSessionResource extends ResourceBase implements ContainerInjectionInterface {

  use PlainResourceTrait;

  private const TYPE = 'bb_vpn_session';

  private const FIELDS = ['login_server', 'machine_uuid', 'may_join', 'ssh_user', 'host'];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountInterface $currentUser,
    private readonly ConductorRegistrar $registrar,
    private readonly WorkspaceResolverInterface $workspaceResolver,
    private readonly MachineVisibilityInterface $visibility,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('current_user'),
      $container->get('bb_core.conductor_registrar'),
      $container->get(WorkspaceResolverInterface::class),
      $container->get(MachineVisibilityInterface::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getRouteResourceTypes(Route $route, string $route_name): array {
    return [self::plainResourceType(self::TYPE, self::FIELDS)];
  }

  /**
   * Handles the session POST: `{conductor_id}`.
   */
  public function process(Request $request): ResourceResponse {
    $runner_id = $this->requestAttributes($request)['conductor_id'] ?? NULL;
    $conductor = $this->registrar->callerConductor(is_string($runner_id) ? $runner_id : '', $this->currentUser);
    // The resolver memoizes the object; load it for the current value.
    $id = $this->workspaceResolver->resolve($conductor)?->id();
    $workspace = $id === NULL ? NULL : $this->entityTypeManager->getStorage('bb_workspace')->load($id);
    $login = $workspace instanceof BbWorkspaceInterface ? $workspace->get('vpn_login_server')->value : NULL;
    $machine = $conductor->getMachine();
    $values = [
      'login_server' => is_string($login) && $login !== '' ? $login : NULL,
      'machine_uuid' => $machine?->uuid(),
      'may_join' => $machine === NULL || $this->visibility->mayJoinNetwork($machine),
      'ssh_user' => $machine?->getSshUser() ?? 'bakers',
      'host' => $machine === NULL ? NULL : MachineConnectionUrl::privateHost($machine->getHostKey()),
    ];
    return $this->plainResponse($request, self::plainResourceType(self::TYPE, self::FIELDS), (string) $conductor->uuid(), $values);
  }

}
