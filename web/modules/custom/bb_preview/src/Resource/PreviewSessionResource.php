<?php

declare(strict_types=1);

namespace Drupal\bb_preview\Resource;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Conductor\ConductorRegistrar;
use Drupal\bb_inbox\Resource\PlainResourceTrait;
use Drupal\bb_preview\PreviewNames;
use Drupal\bb_preview\PreviewSettings;
use Drupal\jsonapi\ResourceResponse;
use Drupal\jsonapi_resources\Resource\ResourceBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * A runner's preview transport settings, and with `issue` a new token.
 *
 * The token is shown once and replaces the runner's earlier one.
 */
final class PreviewSessionResource extends ResourceBase implements ContainerInjectionInterface {

  use OwnConductorTrait;
  use PlainResourceTrait;

  private const TYPE = 'bb_preview_session';

  private const FIELDS = ['zone', 'server_addr', 'server_port', 'protocol', 'token'];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountInterface $currentUser,
    private readonly ConductorRegistrar $registrar,
    private readonly PreviewSettings $settings,
    private readonly PreviewNames $names,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('current_user'),
      $container->get('bb_core.conductor_registrar'),
      $container->get(PreviewSettings::class),
      $container->get(PreviewNames::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getRouteResourceTypes(Route $route, string $route_name): array {
    return [self::plainResourceType(self::TYPE, self::FIELDS)];
  }

  /**
   * Handles the session POST: `{conductor_id, issue}`.
   */
  public function process(Request $request): ResourceResponse {
    $attributes = $this->requestAttributes($request);
    $conductor = $this->ownConductor($attributes['conductor_id'] ?? NULL);
    $zone = $this->settings->domain();
    $values = [
      'zone' => $zone,
      'server_addr' => $zone === NULL ? NULL : $this->settings->frpAddr(),
      'server_port' => $zone === NULL ? NULL : $this->settings->frpPort(),
      'protocol' => $zone === NULL ? NULL : $this->settings->frpProtocol(),
      'token' => $zone !== NULL && ($attributes['issue'] ?? FALSE) === TRUE ? $this->names->issueToken($conductor) : NULL,
    ];
    return $this->plainResponse($request, self::plainResourceType(self::TYPE, self::FIELDS), (string) $conductor->uuid(), $values);
  }

}
