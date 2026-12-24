<?php

declare(strict_types=1);

namespace Drupal\bb_preview\Resource;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Access\VpnNetwork;
use Drupal\bb_core\Access\WorkspaceResolverInterface;
use Drupal\bb_core\Conductor\ConductorRegistrar;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_inbox\Resource\PlainResourceTrait;
use Drupal\jsonapi\ResourceResponse;
use Drupal\jsonapi_resources\Resource\ResourceBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Route;

/**
 * A runner asks to join the Headscale of its workspace's private network.
 *
 * It names the ID of its waiting login, which the operator's policy sync then
 * admits. The ID admits nothing by itself and is never logged. The machine is
 * the runner's own record, never one the request names.
 */
final class VpnJoinResource extends ResourceBase implements ContainerInjectionInterface {

  use PlainResourceTrait;

  private const TYPE = 'bb_vpn_join';

  private const FIELDS = ['machine_id'];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountInterface $currentUser,
    private readonly ConductorRegistrar $registrar,
    private readonly WorkspaceResolverInterface $workspaceResolver,
    private readonly VpnNetwork $network,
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
      $container->get(VpnNetwork::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getRouteResourceTypes(Route $route, string $route_name): array {
    return [self::plainResourceType(self::TYPE, self::FIELDS)];
  }

  /**
   * Handles the join POST: `{conductor_id, login_id}`.
   */
  public function process(Request $request): ResourceResponse {
    $attributes = $this->requestAttributes($request);
    $runner_id = $attributes['conductor_id'] ?? NULL;
    $conductor = $this->registrar->callerConductor(is_string($runner_id) ? $runner_id : '', $this->currentUser);
    $login_id = $attributes['login_id'] ?? NULL;
    if (!is_string($login_id) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $login_id)) {
      throw new UnprocessableEntityHttpException('login_id must be the ID of a waiting login.');
    }
    // The resolver memoizes the object; load it for the current value.
    $id = $this->workspaceResolver->resolve($conductor)?->id();
    $workspace = $id === NULL ? NULL : $this->entityTypeManager->getStorage('bb_workspace')->load($id);
    if (!$workspace instanceof BbWorkspaceInterface || $workspace->get('vpn_login_server')->isEmpty()) {
      throw new ConflictHttpException('The workspace of this runner names no VPN login server.');
    }
    $machine = $conductor->getMachine();
    if (!$machine instanceof BbMachineInterface) {
      throw new ConflictHttpException('This runner has no machine.');
    }
    try {
      $this->network->requestJoin($workspace, $machine, $login_id);
    }
    catch (\DomainException $e) {
      throw new ConflictHttpException($e->getMessage(), $e);
    }
    return $this->plainResponse($request, self::plainResourceType(self::TYPE, self::FIELDS), (string) $conductor->uuid(), [
      'machine_id' => (string) $machine->get('host_key')->value,
    ]);
  }

}
