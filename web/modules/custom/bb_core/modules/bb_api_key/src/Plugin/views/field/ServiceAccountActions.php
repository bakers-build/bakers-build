<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Plugin\views\field;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Url;
use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\bb_api_key\ServiceAccountProvisioner;
use Drupal\user\UserInterface;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\ResultRow;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * One row's actions menu: Profile, Manage API keys, Disable and Hand over.
 *
 * The same actions the account's profile offers, each where its route grants
 * it. A disabled account offers only Hand over, while it still owns groups or
 * teams (`ServiceAccountManager::issueKey()` would refuse the others anyway;
 * this only keeps the controls off the row).
 */
#[ViewsField('bb_service_account_actions')]
final class ServiceAccountActions extends FieldPluginBase {

  /**
   * Reads each row's workspace.
   */
  protected ServiceAccountManager $serviceAccountManager;

  /**
   * Lists what each row owns.
   */
  protected ServiceAccountProvisioner $provisioner;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->serviceAccountManager = $container->get(ServiceAccountManager::class);
    $instance->provisioner = $container->get(ServiceAccountProvisioner::class);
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
   *   The action menu, or an empty string without an action.
   */
  public function render(ResultRow $values) {
    $user = $this->getEntity($values);
    $workspace = $user instanceof UserInterface ? $this->serviceAccountManager->workspace($user) : NULL;
    if ($workspace === NULL) {
      return '';
    }
    $list = Url::fromRoute('view.bb_service_accounts.settings', ['bb_workspace' => $workspace->getSlug()])->toString();
    $route = ['bb_workspace' => $workspace->getSlug(), 'user' => $user->id()];
    $links = !$user->isActive() ? [] : [
      [
        $this->t('Profile'),
        Url::fromRoute('bb_core.user.profile', ['user' => $user->id()], ['query' => ['destination' => $list]]),
      ],
      [$this->t('Manage API keys'), Url::fromRoute('view.bb_api_keys.page', ['user' => $user->id()])],
      [$this->t('Disable'), Url::fromRoute('bb_api_key.service_account.disable', $route)],
    ];
    if ($this->provisioner->ownedBy($user) !== []) {
      $links[] = [$this->t('Hand over'), Url::fromRoute('bb_api_key.service_account.hand_over', $route)];
    }
    $cacheability = new CacheableMetadata();
    $items = [];
    foreach ($links as [$label, $url]) {
      $access = $url->access(NULL, TRUE);
      $cacheability->addCacheableDependency($access);
      if ($access->isAllowed()) {
        $items[] = ['label' => (string) $label, 'url' => $url->toString()];
      }
    }
    // Status is read from the user, which core does not tag here.
    $build = $items === [] ? [] : [
      '#type' => 'component',
      '#component' => 'bb_theme:action_menu',
      '#props' => [
        'label' => (string) $this->t('Actions for @name', ['@name' => $user->getAccountName()]),
        'items' => $items,
      ],
    ];
    $cacheability->setCacheMaxAge(0)->applyTo($build);
    return $build;
  }

}
