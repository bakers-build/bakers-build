<?php

declare(strict_types=1);

namespace Drupal\bb_core\OpenIdConnect;

use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Access\VpnMembers;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Install\VpnConsumer;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Limits the sign-in to a private network to the identity, and to members.
 *
 * Simple OAuth lets a client request any scope, and these clients skip the
 * consent screen, so a bakers scope would hand over the person's session. Only
 * a workspace's own Headscale is limited to members.
 */
final class VpnMembersOnly implements EventSubscriberInterface {

  public function __construct(
    private readonly AccountInterface $currentUser,
    private readonly EntityRepositoryInterface $entityRepository,
    private readonly VpnMembers $members,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After routing (32), so the route name is known.
    return [KernelEvents::REQUEST => ['onRequest', 0]];
  }

  /**
   * Checks a signed-in person's authorize request.
   *
   * Anonymous requests get no code: they are redirected to the login, which
   * comes back here.
   */
  public function onRequest(RequestEvent $event): void {
    $request = $event->getRequest();
    if ($request->attributes->get('_route') !== 'oauth2_token.authorize' || $this->currentUser->isAnonymous()) {
      return;
    }
    $client_id = VpnConsumer::requestedClientId((string) $request->query->get('client_id'));
    if ($client_id === NULL) {
      return;
    }
    if (array_diff(array_filter(explode(' ', (string) $request->query->get('scope'))), VpnConsumer::SCOPES) !== []) {
      throw new AccessDeniedHttpException('The private network may only ask who signs in.');
    }
    $uuid = VpnConsumer::workspaceUuid($client_id);
    if ($uuid === NULL) {
      return;
    }
    $workspace = $this->entityRepository->loadEntityByUuid('bb_workspace', $uuid);
    if (!$workspace instanceof BbWorkspaceInterface
      || !isset($this->members->uuids($workspace)[(int) $this->currentUser->id()])) {
      throw new AccessDeniedHttpException('Only active members of the workspace may sign in to its private network.');
    }
  }

}
