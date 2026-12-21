<?php

declare(strict_types=1);

namespace Drupal\bb_core\Resource;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Access\MachineVisibilityInterface;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\jsonapi\JsonApiResource\LinkCollection;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\jsonapi\JsonApiResource\ResourceObjectData;
use Drupal\jsonapi\ResourceResponse;
use Drupal\jsonapi\ResourceType\ResourceType;
use Drupal\jsonapi\ResourceType\ResourceTypeAttribute;
use Drupal\jsonapi_resources\Resource\ResourceBase;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * Per machine the e-mails of its active viewers, plus blocked accounts.
 *
 * The read side of the private-network policy sync: the sync grants each
 * viewer port 22 on the machine's node and removes blocked accounts' nodes.
 */
final class MachineVisibilityResource extends ResourceBase implements ContainerInjectionInterface {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly MachineVisibilityInterface $visibility,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('bb_core.machine_visibility'),
    );
  }

  /**
   * Only a service account reads it; a human holding the role does not.
   */
  public function access(AccountInterface $account): AccessResultInterface {
    $user = $this->entityTypeManager->getStorage('user')->load($account->id());
    // The marker is read by name: bb_api_key declares it and depends on bb_core.
    $bot = $user instanceof UserInterface && $user->hasField('bb_service_workspace') && !$user->get('bb_service_workspace')->isEmpty();
    return AccessResult::allowedIf($bot)->setCacheMaxAge(0);
  }

  /**
   * Returns the machines with their viewers and the blocked accounts.
   */
  public function process(Request $request, array $resource_types): ResourceResponse {
    $users = $this->entityTypeManager->getStorage('user');
    $machines = [];
    foreach ($this->entityTypeManager->getStorage('bb_machine')->loadMultiple() as $machine) {
      assert($machine instanceof BbMachineInterface);
      $viewers = array_filter(
        $users->loadMultiple($this->visibility->viewerIds($machine)),
        static fn ($user): bool => $user instanceof UserInterface && $user->isActive(),
      );
      $machines[] = [
        'machine_id' => (string) $machine->get('host_key')->value,
        'viewers' => $this->mails($viewers),
      ];
    }
    usort($machines, static fn (array $a, array $b): int => strcmp($a['machine_id'], $b['machine_id']));
    $blocked = $users->loadMultiple($users->getQuery()->accessCheck(FALSE)->condition('status', 0)->condition('uid', 0, '>')->execute());

    $resourceType = reset($resource_types);
    assert($resourceType instanceof ResourceType);
    $object = new ResourceObject(
      (new CacheableMetadata())->setCacheMaxAge(0),
      $resourceType,
      'machine-visibility',
      NULL,
      ['machines' => $machines, 'blocked' => $this->mails($blocked)],
      new LinkCollection([]),
    );
    return $this->createJsonapiResponse(new ResourceObjectData([$object], 1), $request);
  }

  /**
   * {@inheritdoc}
   */
  public function getRouteResourceTypes(Route $route, string $route_name): array {
    $type = new ResourceType(
      'bb_machine_visibility',
      'bb_machine_visibility',
      \stdClass::class,
      FALSE,
      FALSE,
      FALSE,
      FALSE,
      [
        'machines' => new ResourceTypeAttribute('machines'),
        'blocked' => new ResourceTypeAttribute('blocked'),
      ],
      'bakers-machine-visibility',
    );
    $type->setRelatableResourceTypes([]);
    return [$type];
  }

  /**
   * The sorted, non-empty e-mails of users.
   *
   * @param array<\Drupal\Core\Entity\EntityInterface> $users
   *   The users.
   *
   * @return list<string>
   *   Their e-mails, ascending.
   */
  private function mails(array $users): array {
    $mails = [];
    foreach ($users as $user) {
      if ($user instanceof UserInterface && $user->getEmail()) {
        $mails[] = $user->getEmail();
      }
    }
    sort($mails);
    return $mails;
  }

}
