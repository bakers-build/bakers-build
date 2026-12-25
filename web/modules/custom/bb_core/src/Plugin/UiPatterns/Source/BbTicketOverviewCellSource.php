<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\bb_core\Deployment\DeploymentLookup;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Plugin\Field\FieldFormatter\TicketCellRenderTrait;
use Drupal\bb_core\Ticket\ProjectOverviewTickets;
use Drupal\bb_core\Ticket\TicketHealth;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * One fact of a project Overview row, read from the row's own ticket.
 *
 * `reason`: the health reason badge; `progress`: an epic's progress bar;
 * `environments` and `count`: a shipment's targets and carried tickets. Each
 * is a per-row aggregate through the existing services, never a list.
 */
#[Source(
  id: 'bb_ticket_overview_cell',
  label: new TranslatableMarkup('[bakers.build] Ticket Overview cell'),
  description: new TranslatableMarkup('The reason, epic progress, environments or carried count of an Overview row.'),
  prop_types: ['slot'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_ticket', label: new TranslatableMarkup('Ticket'), required: TRUE),
  ],
)]
final class BbTicketOverviewCellSource extends SourcePluginBase implements ContainerFactoryPluginInterface {

  use TicketCellRenderTrait;

  /**
   * Names a health reason.
   */
  protected TicketHealth $health;

  /**
   * The request time the reason ages from.
   */
  protected TimeInterface $time;

  /**
   * Counts an epic's children by work state.
   */
  protected ProjectOverviewTickets $overview;

  /**
   * Reads a shipment's environments and carried tickets.
   */
  protected DeploymentLookup $deployments;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->health = $container->get('bb_core.ticket_health');
    $instance->time = $container->get('datetime.time');
    $instance->overview = $container->get(ProjectOverviewTickets::class);
    $instance->deployments = $container->get('bb_core.deployment_lookup');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, string>
   *   The default settings.
   */
  public function defaultSettings(): array {
    return ['part' => 'reason'] + parent::defaultSettings();
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function settingsForm(array $form, FormStateInterface $form_state): array {
    $form['part'] = [
      '#type' => 'select',
      '#title' => $this->t('Part'),
      '#options' => [
        'reason' => $this->t('Health reason'),
        'progress' => $this->t('Epic progress'),
        'environments' => $this->t('Shipment environments'),
        'count' => $this->t('Shipment ticket count'),
      ],
      '#default_value' => $this->getSetting('part'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    try {
      $ticket = $this->getContextValue('entity');
    }
    catch (\Exception) {
      return [];
    }
    if (!$ticket instanceof BbTicketInterface || $ticket->isNew()) {
      return [];
    }
    return match ($this->getSetting('part')) {
      'reason' => $this->reason($ticket),
      'progress' => $this->progress($ticket),
      'environments' => $this->cellElement([
        'kind' => 'text',
        'value' => implode(', ', $this->deployments->environmentLabels($ticket)) ?: '—',
      ]),
      'count' => $this->count($ticket),
      default => [],
    };
  }

  /**
   * The reason badge, aged per request; nothing for a healthy ticket.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private function reason(BbTicketInterface $ticket): array {
    if ($ticket->get('health_reason')->isEmpty()) {
      return [];
    }
    $now = $this->time->getRequestTime();
    $reason = $this->health->reasonText((string) $ticket->get('health_reason')->value, (int) $ticket->get('health_moved')->value, $now);
    return $this->cellElement([
      'kind' => 'badge',
      'label' => (string) $reason,
      'tone' => $ticket->get('health')->value === 'critical' ? 'critical' : 'attention',
      'dot' => TRUE,
    ]) + ['#cache' => ['max-age' => 0]];
  }

  /**
   * The epic's progress over its direct children.
   *
   * @return array<string, mixed>
   *   A `progress` component.
   */
  private function progress(BbTicketInterface $epic): array {
    $counts = $this->overview->epicProgress([$epic])[(int) $epic->id()];
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:progress',
      '#props' => $counts + [
        'identifier' => $epic->getIdentifier(),
        'title' => (string) $epic->label(),
        'url' => $epic->toUrl()->toString(),
        'percent' => $counts['total'] > 0 ? (int) round(100 * $counts['done'] / $counts['total']) : 0,
      ],
      '#cache' => ['tags' => ['bb_ticket_list'], 'contexts' => ['user']],
    ];
  }

  /**
   * The carried tickets, linking to the project's tickets of this shipment.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private function count(BbTicketInterface $deployment): array {
    $project = $deployment->get('project_id')->entity;
    if ($project === NULL) {
      return [];
    }
    $count = $this->deployments->carriedCount($deployment);
    return $this->cellElement([
      'kind' => 'link',
      'value' => (string) $this->formatPlural($count, '1 ticket', '@count tickets'),
      'url' => Url::fromUserInput($project->toUrl()->toString() . '/tickets', [
        'query' => ['deployment' => $deployment->getIdentifier(), 'closed' => 'all'],
      ])->toString(),
    ]) + ['#cache' => ['tags' => ['bb_ticket_list'], 'contexts' => ['user']]];
  }

}
