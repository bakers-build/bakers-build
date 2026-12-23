<?php

declare(strict_types=1);

namespace Drupal\bb_preview\Resource;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Conductor\ConductorRegistrar;
use Drupal\bb_inbox\Resource\PlainResourceTrait;
use Drupal\bb_preview\PreviewNames;
use Drupal\bb_preview\PreviewSettings;
use Drupal\jsonapi\ResourceResponse;
use Drupal\jsonapi_resources\Resource\ResourceBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Route;

/**
 * The preview host the server assigns to a ticket's service on a runner.
 */
final class PreviewHostResource extends ResourceBase implements ContainerInjectionInterface {

  use PlainResourceTrait;

  private const TYPE = 'bb_preview_host';

  public function __construct(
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
    return [self::plainResourceType(self::TYPE, ['host'])];
  }

  /**
   * Handles the host POST: `{conductor_id, ticket, key}`.
   */
  public function process(Request $request): ResourceResponse {
    $attributes = $this->requestAttributes($request);
    $id = $attributes['conductor_id'] ?? NULL;
    $conductor = $this->registrar->callerConductor(is_string($id) ? $id : '', $this->currentUser);
    $domain = $this->settings->domain() ?? throw new NotFoundHttpException('This server offers no previews.');
    $key = $attributes['key'] ?? NULL;
    $identifier = $attributes['ticket'] ?? NULL;
    if (!is_string($key) || preg_match('/^[a-z0-9_-]{1,40}$/i', $key) !== 1 || !is_string($identifier) || $identifier === '') {
      throw new UnprocessableEntityHttpException('A ticket identifier and a service key are required.');
    }
    $ticket = $this->names->ticket($identifier);
    if ($ticket === NULL || $ticket->getConductor()?->id() !== $conductor->id()) {
      throw new AccessDeniedHttpException('The ticket is not on this runner.');
    }
    try {
      $host = $this->names->assigned($conductor, $ticket, $key) . ".$domain";
    }
    catch (\LengthException $e) {
      throw new UnprocessableEntityHttpException($e->getMessage());
    }
    return $this->plainResponse($request, self::plainResourceType(self::TYPE, ['host']), (string) $ticket->uuid() . ":$key", ['host' => $host]);
  }

}
