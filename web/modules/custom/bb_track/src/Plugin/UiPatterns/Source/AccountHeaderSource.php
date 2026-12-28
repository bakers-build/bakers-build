<?php

declare(strict_types=1);

namespace Drupal\bb_track\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_track\AccountFigures;
use Drupal\bb_track\AccountFormat;
use Drupal\bb_track\AccountValidation;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Form\AccountActionsForm;
use Drupal\bb_track\Form\AccountEditForm;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The shell's page header on the page of a billing account.
 *
 * The setting `part` names the slot it fills: breadcrumb, subline or actions.
 * Empty on every other route and for whoever may not edit the project.
 */
#[Source(
  id: 'bb_track_account_header',
  label: new TranslatableMarkup('[bakers.build] Billing account header'),
  description: new TranslatableMarkup('Breadcrumb, budget message with terms, or actions of a billing account.'),
  prop_types: ['slot'],
)]
final class AccountHeaderSource extends SourcePluginBase implements ContainerFactoryPluginInterface {

  /**
   * The figures of the account.
   */
  protected AccountFigures $figures;

  /**
   * Builds Make default and Archive.
   */
  protected FormBuilderInterface $forms;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->figures = $container->get('bb_track.account_figures');
    $instance->forms = $container->get('form_builder');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function defaultSettings(): array {
    return ['part' => 'subline'];
  }

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    $build = ['#cache' => ['contexts' => ['url.path', 'route']]];
    $account = $this->routeMatch->getParameter('bb_track_account');
    $project = $this->routeMatch->getParameter('bb_project');
    if ($this->routeMatch->getRouteName() !== 'bb_track.account_page' || !$account instanceof Account
      || !$project instanceof BbProjectInterface || (int) $account->get('project_id')->target_id !== (int) $project->id()) {
      return $build;
    }
    $access = $project->access('update', NULL, TRUE);
    $cache = CacheableMetadata::createFromRenderArray($build)
      ->addCacheableDependency($access)
      ->addCacheableDependency($project)
      ->addCacheableDependency($account)
      ->addCacheTags([
        'bb_track_worklog_list',
        'bb_track_billing_sheet_list',
        'bb_track_milestone_fee_list',
        'bb_milestone_list',
      ])
      ->addCacheContexts(['user'])
      // The current month and the day of a release move without a write.
      ->setCacheMaxAge(0);
    if ($access->isAllowed()) {
      $build += match ($this->getSetting('part')) {
        'breadcrumb' => $this->breadcrumb($project),
        'actions' => $this->actions($project, $account),
        default => $this->subline($account),
      };
    }
    $cache->applyTo($build);
    return $build;
  }

  /**
   * Projects, the project and its billing accounts.
   *
   * @return array<string, mixed>
   *   The component.
   */
  private function breadcrumb(BbProjectInterface $project): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:breadcrumb',
      '#props' => [
        'label' => (string) $this->t('Breadcrumb'),
        'items' => [
          [
            'label' => (string) $this->t('Projects'),
            'url' => Url::fromRoute('view.projects.workspace_list')->toString(),
          ],
          ['label' => (string) $project->label(), 'url' => $project->toUrl()->toString()],
          [
            'label' => (string) $this->t('Billing accounts'),
            'url' => Url::fromRoute('bb_track.account', ['bb_project' => $project->uuid()])->toString(),
          ],
        ],
      ],
    ];
  }

  /**
   * Make default and Archive, then Edit for an account that is not archived.
   *
   * @return array<string, mixed>
   *   The form and the button.
   */
  private function actions(BbProjectInterface $project, Account $account): array {
    // Also when it shows no button: a page loaded earlier may still post one.
    $build = ['form' => $this->forms->getForm(AccountActionsForm::class, $account)];
    if (!$account->get('active')->value) {
      return $build;
    }
    $page = Url::fromRoute('bb_track.account_page', [
      'bb_project' => $project->uuid(),
      'bb_track_account' => $account->id(),
    ]);
    $button = AccountEditForm::trigger($project, $account, (string) $this->t('Edit'), 'neutral', FALSE, $page);
    $button['#slots']['icon'] = [
      '#type' => 'component',
      '#component' => 'bb_theme:icon',
      '#props' => ['name' => 'pencil', 'size' => 'sm'],
    ];
    return $build + ['edit' => $button];
  }

  /**
   * The message of an exceeded budget, the type and the terms.
   *
   * @return array<string, mixed>
   *   The badges and the text.
   */
  private function subline(Account $account): array {
    $detail = $this->figures->detail($account);
    $build = [];
    $exceeded = AccountFormat::exceeded($detail);
    if ($exceeded !== NULL) {
      $build['exceeded'] = self::badge(['label' => $exceeded, 'tone' => 'critical', 'dot' => TRUE, 'plain' => TRUE]);
    }
    $build['type'] = self::badge(['label' => AccountFormat::fullType($account), 'appearance' => 'outline']);
    $terms = $this->terms($account, $detail);
    if ($terms !== '') {
      $build['terms'] = [
        '#type' => 'component',
        '#component' => 'bb_theme:text',
        '#props' => ['text' => $terms, 'as' => 'span', 'size' => 'meta', 'tone' => 'light'],
      ];
    }
    return $build;
  }

  /**
   * The months of a monthly fee, else the fees and the first recorded day.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account.
   * @param array<string, mixed> $detail
   *   Its figures.
   */
  private function terms(Account $account, array $detail): string {
    $kind = AccountValidation::feeKind($account);
    if ($kind === 'monthly') {
      return AccountFormat::months($account);
    }
    return implode(' · ', array_filter([
      $kind === 'milestones' ? (string) $this->formatPlural(count($detail['parts']), '1 milestone', '@count milestones') : '',
      $detail['started'] === NULL ? '' : (string) $this->t('started @date', ['@date' => AccountFormat::day($detail['started'])]),
    ]));
  }

  /**
   * A badge.
   *
   * @param array<string, mixed> $props
   *   Its props.
   *
   * @return array<string, mixed>
   *   The component.
   */
  private static function badge(array $props): array {
    return ['#type' => 'component', '#component' => 'bb_theme:badge', '#props' => $props];
  }

}
