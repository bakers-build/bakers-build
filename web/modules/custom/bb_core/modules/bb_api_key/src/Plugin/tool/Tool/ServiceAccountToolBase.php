<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Plugin\tool\Tool;

use Drupal\bb_api_key\ApiKeyManager;
use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\bb_api_key\ServiceAccountProvisioner;
use Drupal\bb_core\Entity\BbTeamInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\consumers\Entity\ConsumerInterface;
use Drupal\tool\Tool\ToolBase;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Resolves the teams, accounts and keys a service-account tool may touch.
 *
 * Every lookup that fails, or names something the caller may not manage,
 * gives the same refusal, so a tool never reveals what exists elsewhere.
 */
abstract class ServiceAccountToolBase extends ToolBase {

  /**
   * The service-account manager.
   */
  protected ServiceAccountManager $manager;

  /**
   * Who may manage which service accounts; its mayManage() is the gate.
   */
  protected ServiceAccountProvisioner $provisioner;

  /**
   * The API key manager, for expiry dates.
   */
  protected ApiKeyManager $apiKeys;

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entities;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->manager = $container->get(ServiceAccountManager::class);
    $instance->provisioner = $container->get(ServiceAccountProvisioner::class);
    $instance->apiKeys = $container->get(ApiKeyManager::class);
    $instance->entities = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * A team the caller may add service accounts to.
   *
   * @throws \InvalidArgumentException
   */
  protected function manageableTeam(string $uuid, ?UserInterface $bot = NULL): BbTeamInterface {
    $team = $this->byUuid('bb_team', $uuid);
    $workspace = $team instanceof BbTeamInterface ? $team->get('workspace_id')->entity : NULL;
    if (!$workspace instanceof BbWorkspaceInterface || !$this->provisioner->mayManage($workspace, $this->currentUser, $bot, $team)) {
      throw new \InvalidArgumentException(sprintf('Team %s does not exist or you may not manage it.', $uuid));
    }
    return $team;
  }

  /**
   * A service account the caller may manage.
   *
   * @throws \InvalidArgumentException
   */
  protected function manageableAccount(string $uuid): UserInterface {
    $user = $this->byUuid('user', $uuid);
    $workspace = $user instanceof UserInterface ? $this->manager->workspace($user) : NULL;
    if (!$workspace instanceof BbWorkspaceInterface || !$this->provisioner->mayManage($workspace, $this->currentUser, $user)) {
      throw new \InvalidArgumentException(sprintf('Service account %s does not exist or you may not manage it.', $uuid));
    }
    return $user;
  }

  /**
   * One managed key of the account, by client ID.
   *
   * @throws \InvalidArgumentException
   */
  protected function keyOf(UserInterface $user, string $clientId): ConsumerInterface {
    foreach ($this->manager->managedConsumers($user) as $consumer) {
      if ((string) $consumer->get('client_id')->value === $clientId) {
        return $consumer;
      }
    }
    throw new \InvalidArgumentException(sprintf('Key %s does not exist on this service account.', $clientId));
  }

  /**
   * The workspace a team belongs to.
   */
  protected function workspaceOf(BbTeamInterface $team): BbWorkspaceInterface {
    $workspace = $team->get('workspace_id')->entity;
    assert($workspace instanceof BbWorkspaceInterface);
    return $workspace;
  }

  /**
   * The `expires` input, or the default expiry date.
   *
   * @param array<string, mixed> $values
   *   The tool input.
   */
  protected function expiry(array $values): string {
    $expires = (string) ($values['expires'] ?? '');
    return $expires !== '' ? $expires : $this->apiKeys->defaultExpiryDate();
  }

  /**
   * An entity by UUID, without access checks; callers decide access.
   */
  private function byUuid(string $type, string $uuid): mixed {
    $entities = $this->entities->getStorage($type)->loadByProperties(['uuid' => $uuid]);
    return reset($entities) ?: NULL;
  }

}
