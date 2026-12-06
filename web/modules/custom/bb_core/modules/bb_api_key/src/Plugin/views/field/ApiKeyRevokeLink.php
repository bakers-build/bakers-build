<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Plugin\views\field;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Routing\RedirectDestinationTrait;
use Drupal\Core\Url;
use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\bb_core\Form\OverlayTrigger;
use Drupal\consumers\Entity\ConsumerInterface;
use Drupal\user\UserInterface;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\ResultRow;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A row's Revoke link to this module's own owner-only confirmation form.
 *
 * Never contrib's administrator delete route (`/admin/.../consumer/.../delete`)
 * — that route is permission-gated for administrators, not key owners. A
 * service account's key is revoked through its workspace's route, as on the
 * key's page (`ApiKeyActionsSource`); each keeps its own route access.
 */
#[ViewsField('bb_api_key_revoke_link')]
final class ApiKeyRevokeLink extends FieldPluginBase {

  use RedirectDestinationTrait;

  /**
   * Resolves a service account's workspace.
   */
  protected ServiceAccountManager $serviceAccountManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->serviceAccountManager = $container->get(ServiceAccountManager::class);
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function query(): void {
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>|string
   *   The revoke link render array, or an empty string without one.
   */
  public function render(ResultRow $values) {
    $key = $this->getEntity($values);
    $owner = $key instanceof ConsumerInterface ? $key->get('owner_id')->entity : NULL;
    if (!$owner instanceof UserInterface) {
      return '';
    }
    $workspace = $this->serviceAccountManager->workspace($owner);
    // A service account's key: its workspace's form, then back to this list.
    $url = $workspace === NULL
      ? Url::fromRoute('bb_api_key.delete', ['user' => $owner->id(), 'consumer' => $key->id()])
      : Url::fromRoute('bb_api_key.service_account.key_revoke', [
        'bb_workspace' => $workspace->getSlug(),
        'user' => $owner->id(),
        'consumer' => $key->id(),
      ], ['query' => $this->getDestinationArray()]);
    $access = $url->access(NULL, TRUE);
    $build = $access->isAllowed() ? ['#type' => 'link', '#title' => $this->t('Revoke'), '#url' => $url] : [];
    if ($workspace === NULL && $build !== []) {
      // A personal key's revoke confirm opens as a dialog over this list; the
      // href is the page.
      $build['#url'] = (clone $url)->setOption('attributes', OverlayTrigger::attributes($url));
      $build['#attached']['library'][] = 'core/drupal.htmx';
    }
    CacheableMetadata::createFromObject($key)
      ->addCacheableDependency($access)
      ->addCacheContexts(['url.path', 'url.query_args'])
      ->applyTo($build);
    return $build;
  }

}
