<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Project\ProjectHealth;
use Drupal\bb_core\Ticket\ProjectOverviewTickets;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

/**
 * One section of the project Overview that is no list of tickets.
 *
 * Main column: the metrics and the Open board action while the viewer may
 * view a ticket of the project, else the page empty state. Inspector: the
 * About text and the Properties Edit link. Needs attention, Epics and
 * Shipments are views of the `project_overview` view.
 */
#[Source(
  id: 'bb_project_overview',
  label: new TranslatableMarkup('[bakers.build] Project overview'),
  description: new TranslatableMarkup('Metrics, Open board, empty state, About or Edit of a project.'),
  prop_types: ['slot'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_project', label: new TranslatableMarkup('Project'), required: TRUE),
  ],
)]
final class ProjectOverviewSource extends SourcePluginBase implements ContainerFactoryPluginInterface {

  /**
   * Answers whether the viewer sees a ticket of the project.
   */
  protected ProjectOverviewTickets $overview;

  /**
   * Counts the tickets where a person has to act.
   */
  protected ProjectHealth $health;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->overview = $container->get(ProjectOverviewTickets::class);
    $instance->health = $container->get('bb_core.project_health');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function defaultSettings(): array {
    return ['section' => ''] + parent::defaultSettings();
  }

  /**
   * {@inheritdoc}
   */
  public function settingsForm(array $form, FormStateInterface $form_state): array {
    $form['section'] = [
      '#type' => 'select',
      '#title' => $this->t('Section'),
      '#options' => [
        'metrics' => $this->t('Metrics'),
        'board' => $this->t('Open board'),
        'empty' => $this->t('Empty state'),
        'description' => $this->t('About'),
        'edit' => $this->t('Edit link'),
      ],
      '#default_value' => $this->getSetting('section') ?? '',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    $project = $this->project();
    if ($project === NULL || $project->isNew() || !$project->access('view')) {
      return [];
    }
    $section = (string) ($this->getSetting('section') ?? '');
    // The ticket sections and the empty state exclude each other.
    if (in_array($section, ['metrics', 'board', 'empty'], TRUE)
      && $this->overview->hasTickets($project) === ($section === 'empty')) {
      return [];
    }
    return match ($section) {
      'metrics' => $this->metrics($project),
      'board' => $this->boardButton($project),
      'empty' => $this->emptyState(),
      'description' => $this->description($project),
      'edit' => $this->editLink($project),
      default => [],
    };
  }

  /**
   * {@inheritdoc}
   */
  public function alterComponent(array $element): array {
    $element = parent::alterComponent($element);
    $metadata = CacheableMetadata::createFromRenderArray($element);
    $project = $this->project();
    if ($project !== NULL) {
      $metadata->addCacheableDependency($project);
      // Memberships decide which tickets the viewer sees, so the empty state.
      $metadata->addCacheTags(['bb_ticket_list', 'og_membership_list']);
    }
    $metadata->addCacheContexts(['user']);
    $metadata->applyTo($element);
    return $element;
  }

  /**
   * The About text: the description, or the faint empty mark.
   *
   * @return array<string, mixed>
   *   A `text` component.
   */
  private function description(BbProjectInterface $project): array {
    $text = trim((string) $project->get('description')->value);
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:text',
      '#props' => [
        'text' => $text === '' ? '—' : $text,
        'as' => 'p',
        'size' => 'body',
        'tone' => $text === '' ? 'faint' : 'default',
        'align' => 'start',
      ],
    ];
  }

  /**
   * The Unhealthy, Intake and In progress tiles.
   *
   * @return array<string, mixed>
   *   A three-column zone, never cached.
   */
  private function metrics(BbProjectInterface $project): array {
    $unhealthy = $this->health->unhealthyCount($project);
    $counts = $this->health->workStateCounts($project);
    $tiles = [
      [
        'label' => (string) $this->t('Unhealthy'),
        'value' => (string) $unhealthy,
        'detail' => (string) ($unhealthy > 0 ? $this->t('need a person now') : $this->t('nothing blocks the flow')),
        'info' => (string) $this->t('Open tickets where a person has to act now.'),
        'source' => 'bb_core.project_health',
        'tone' => $unhealthy > 0 ? 'attention' : 'neutral',
        'url' => $this->boardUrl($project, ['health' => 'unhealthy']),
      ],
      [
        'label' => (string) $this->t('Intake'),
        'value' => (string) $counts['intake'],
        'detail' => (string) $this->t('conductor set, not started'),
        'info' => (string) $this->t("The Board's Intake column."),
        'source' => 'bb_ticket.work_state',
      ],
      [
        'label' => (string) $this->t('In progress'),
        'value' => (string) $counts['working'],
        'detail' => (string) $this->t('being worked on'),
        'info' => (string) $this->t("The Board's Working column."),
        'source' => 'bb_ticket.work_state',
      ],
    ];
    $content = [];
    foreach ($tiles as $props) {
      $content[] = [
        '#type' => 'component',
        '#component' => 'bb_theme:stat-tile',
        '#props' => ['size' => 'kpi'] + array_filter($props, static fn (string $value): bool => $value !== ''),
      ];
    }
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:zone',
      '#props' => ['inset' => 'none', 'gap' => 'sm', 'columns' => 3],
      '#slots' => ['content' => $content],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Open board, the action of Needs attention.
   *
   * @return array<string, mixed>
   *   A ghost `button` link, or nothing while the Board is not installed.
   */
  private function boardButton(BbProjectInterface $project): array {
    $board = $this->boardUrl($project);
    return $board === '' ? [] : [
      '#type' => 'component',
      '#component' => 'bb_theme:button',
      '#props' => ['label' => (string) $this->t('Open board'), 'href' => $board, 'variant' => 'ghost'],
    ];
  }

  /**
   * The page empty state of a project without visible tickets.
   *
   * @return array<string, mixed>
   *   An `empty-state` component.
   */
  private function emptyState(): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:empty-state',
      '#props' => [
        'title' => (string) $this->t('No tickets yet'),
        'message' => (string) $this->t('Once tickets arrive, this page shows what needs attention, how epics progress and what happened.'),
        'icon' => 'ticket',
      ],
    ];
  }

  /**
   * Edit, to the project's Settings, for `update` access only.
   *
   * @return array<string, mixed>
   *   A ghost `button` link, or nothing; either varies with the access.
   */
  private function editLink(BbProjectInterface $project): array {
    $access = $project->access('update', NULL, TRUE);
    $build = [];
    if ($access->isAllowed()) {
      $url = Url::fromRoute('bb_core.bb_project.settings', $project->toUrl()->getRouteParameters());
      $build = [
        '#type' => 'component',
        '#component' => 'bb_theme:button',
        '#props' => ['label' => (string) $this->t('Edit'), 'href' => $url->toString(), 'variant' => 'ghost'],
      ];
    }
    CacheableMetadata::createFromObject($access)->applyTo($build);
    return $build;
  }

  /**
   * The project Board's address, or empty while the Board is not installed.
   *
   * @param \Drupal\bb_core\Entity\BbProjectInterface $project
   *   The project.
   * @param array<string, string> $query
   *   Query parameters.
   */
  private function boardUrl(BbProjectInterface $project, array $query = []): string {
    try {
      return Url::fromRoute('view.project_board.project_board', $project->toUrl()->getRouteParameters(), ['query' => $query])->toString();
    }
    catch (RouteNotFoundException) {
      return '';
    }
  }

  /**
   * The project context, if present.
   */
  private function project(): ?BbProjectInterface {
    try {
      $entity = $this->getContextValue('entity');
    }
    catch (\Exception) {
      return NULL;
    }
    return $entity instanceof BbProjectInterface ? $entity : NULL;
  }

}
