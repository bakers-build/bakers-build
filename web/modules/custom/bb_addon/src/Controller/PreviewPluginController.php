<?php

declare(strict_types=1);

namespace Drupal\bb_addon\Controller;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\bb_addon\Preview\PreviewNames;
use Drupal\bb_addon\Preview\PreviewRoutes;
use Drupal\bb_addon\Preview\PreviewSettings;
use Drupal\bb_core\Entity\BbConductorInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The frps server plugin: frps asks before a login and before every proxy.
 *
 * Only a conductor's current token logs in, and only an http proxy on a name
 * the server assigned to one of that conductor's tickets opens.
 */
final class PreviewPluginController implements ContainerInjectionInterface {

  public function __construct(
    private readonly PreviewSettings $settings,
    private readonly PreviewNames $names,
    private readonly PreviewRoutes $routes,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(PreviewSettings::class),
      $container->get(PreviewNames::class),
      $container->get(PreviewRoutes::class),
    );
  }

  /**
   * Answers one plugin call.
   */
  public function handle(string $secret, Request $request): JsonResponse {
    $expected = $this->settings->secret();
    if ($this->settings->domain() === NULL || $expected === NULL || !hash_equals($expected, $secret)) {
      throw new NotFoundHttpException();
    }
    $body = json_decode((string) $request->getContent(), TRUE);
    $content = is_array($body) && is_array($body['content'] ?? NULL) ? $body['content'] : [];
    $answer = match (is_array($body) ? ($body['op'] ?? NULL) : NULL) {
      'Login' => $this->login($content),
      'NewProxy' => $this->newProxy($content),
      'CloseProxy' => $this->closeProxy($content),
      default => self::reject('unknown operation'),
    };
    $response = new JsonResponse($answer);
    $response->headers->set('Cache-Control', 'no-store');
    return $response;
  }

  /**
   * Admits an active conductor's current token and frees its old routes.
   *
   * @param array<string, mixed> $content
   *   The login content.
   *
   * @return array<string, mixed>
   *   The answer.
   */
  private function login(array $content): array {
    $conductor = $this->conductor($content['metas'] ?? NULL);
    if ($conductor === NULL) {
      return self::reject('unknown or revoked token');
    }
    $this->routes->reset((string) $conductor->uuid());
    return ['reject' => FALSE, 'unchange' => TRUE];
  }

  /**
   * Opens only an http proxy on one assigned name, within the route limit.
   *
   * @param array<string, mixed> $content
   *   The proxy content.
   *
   * @return array<string, mixed>
   *   The answer; an allowed proxy gets the server's bandwidth limit.
   */
  private function newProxy(array $content): array {
    $user = is_array($content['user'] ?? NULL) ? $content['user'] : [];
    $conductor = $this->conductor($user['metas'] ?? NULL);
    if ($conductor === NULL) {
      return self::reject('unknown or revoked token');
    }
    if (($content['proxy_type'] ?? NULL) !== 'http') {
      return self::reject('only http proxies');
    }
    $label = $this->label($content);
    $ticket = $label === NULL ? NULL : $this->names->ticketForLabel($conductor, $label);
    if ($ticket === NULL) {
      return self::reject('the name is not assigned to this runner');
    }
    $host = $label . '.' . $this->settings->domain();
    $key = (string) preg_replace('/^.+?-\d+-(.+)-[a-z2-7]{8}$/', '$1', (string) $label);
    if (!$this->routes->add($host, (string) $conductor->uuid(), (string) $ticket->uuid(), $key, (string) ($user['run_id'] ?? ''), (string) ($content['proxy_name'] ?? ''))) {
      return self::reject('route limit reached');
    }
    $content['bandwidth_limit'] = $this->settings->bandwidth();
    $content['bandwidth_limit_mode'] = 'server';
    return ['reject' => FALSE, 'unchange' => FALSE, 'content' => $content];
  }

  /**
   * Frees a closed proxy's host.
   *
   * @param array<string, mixed> $content
   *   The proxy content.
   *
   * @return array<string, mixed>
   *   The answer.
   */
  private function closeProxy(array $content): array {
    $user = is_array($content['user'] ?? NULL) ? $content['user'] : [];
    $conductor = $this->conductor($user['metas'] ?? NULL);
    if ($conductor !== NULL) {
      $this->routes->close((string) $conductor->uuid(), (string) ($user['run_id'] ?? ''), (string) ($content['proxy_name'] ?? ''));
    }
    return ['reject' => FALSE, 'unchange' => TRUE];
  }

  /**
   * The one DNS label the proxy asks for under the zone, else NULL.
   *
   * @param array<string, mixed> $content
   *   The proxy content.
   */
  private function label(array $content): ?string {
    $names = [];
    if (is_string($content['subdomain'] ?? NULL) && $content['subdomain'] !== '') {
      $names[] = strtolower($content['subdomain']);
    }
    $suffix = '.' . $this->settings->domain();
    foreach (is_array($content['custom_domains'] ?? NULL) ? $content['custom_domains'] : [] as $domain) {
      $domain = strtolower((string) $domain);
      if (!$this->settings->isPreviewHost($domain)) {
        return NULL;
      }
      $names[] = substr($domain, 0, -strlen($suffix));
    }
    return count($names) === 1 ? $names[0] : NULL;
  }

  /**
   * The conductor of the token in frpc's metadata.
   */
  private function conductor(mixed $metas): ?BbConductorInterface {
    $token = is_array($metas) ? ($metas['token'] ?? NULL) : NULL;
    return is_string($token) ? $this->names->conductorForToken($token) : NULL;
  }

  /**
   * A refusal.
   *
   * @return array<string, mixed>
   *   The answer.
   */
  private static function reject(string $reason): array {
    return ['reject' => TRUE, 'reject_reason' => $reason];
  }

}
