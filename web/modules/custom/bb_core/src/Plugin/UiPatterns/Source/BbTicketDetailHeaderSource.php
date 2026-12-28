<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Component\Utility\Unicode;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Claim\TicketStallReason;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Deployment\DeploymentLookup;
use Drupal\Core\Template\Attribute;
use Drupal\bb_core\Run\RunSign;
use Drupal\bb_core\Run\RunSummary;
use Drupal\bb_core\Time\BbDate;
use Drupal\state_machine\Plugin\Field\FieldType\StateItemInterface;
use Drupal\state_machine\Plugin\Workflow\WorkflowInterface;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * One part of the summary band in the canvas header: its flow.
 *
 * The ticket's links are the inspector's Links group (BbTicketPropertyForm).
 *
 * The ticket headline is the shell page_header island. The band and its
 * summary, a view of the latest summary comment, are display config.
 */
#[Source(
  id: 'bb_ticket_detail_header',
  label: new TranslatableMarkup('[bakers.build] Ticket detail header'),
  description: new TranslatableMarkup('Ticket workflow state of the summary band.'),
  prop_types: ['slot'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_ticket', label: new TranslatableMarkup('Ticket'), required: TRUE),
  ],
)]
final class BbTicketDetailHeaderSource extends SourcePluginBase implements ContainerFactoryPluginInterface {

  /**
   * Reads the ticket's completed deployment targets.
   */
  protected DeploymentLookup $deploymentLookup;

  /**
   * The state pill's icon per workflow phase.
   */
  private const array PHASE_ICONS = [
    'prepare' => 'status-prepare',
    'running' => 'status-running',
    'review' => 'status-review',
    'done' => 'status-done',
    'cancelled' => 'status-cancelled',
  ];

  /**
   * The stall flag's icon per stall reason.
   */
  private const array STALL_ICONS = [
    'frozen' => 'snowflake',
    'blocked' => 'minus-circle',
    'thread open' => 'branch',
    'no conductor' => 'signpost-missing',
    'conductor no access' => 'signpost-denied',
  ];

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->deploymentLookup = $container->get('bb_core.deployment_lookup');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, string>
   *   The default part.
   */
  public function defaultSettings(): array {
    return ['part' => 'flow'];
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
      '#options' => ['flow' => $this->t('Flow')],
      '#default_value' => $this->getSetting('part') ?? 'flow',
      '#required' => TRUE,
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    $ticket = $this->ticket();
    if ($ticket === NULL) {
      return [];
    }
    return $this->flow($ticket);
  }

  /**
   * {@inheritdoc}
   */
  public function alterComponent(array $element): array {
    $element = parent::alterComponent($element);
    $metadata = CacheableMetadata::createFromRenderArray($element)
      ->addCacheTags(['bb_run_list', 'bb_ticket_list', 'bb_environment_list', 'og_membership_list'])
      ->addCacheContexts(['user']);
    $ticket = $this->ticket();
    if ($ticket !== NULL) {
      $metadata = $metadata->merge(TicketStallReason::cacheability($ticket));
    }
    $metadata->applyTo($element);
    return $element;
  }

  /**
   * The recessive line under the ticket headline, as plain text.
   *
   * The heading itself is the shell page_header island. This is the
   * project / workflow / people sub-line that island still needs, with the
   * creator's age as its label.
   */
  public static function subline(BbTicketInterface $ticket): string {
    return implode(' · ', array_map(
      static fn (string|array $part): string => is_array($part) ? (string) $part['#props']['label'] : $part,
      self::sublineParts($ticket),
    ));
  }

  /**
   * The sub-line as a render array, the creator's age as a time element.
   *
   * @return array<int|string, mixed>
   *   The parts joined by middots; `#cache` carries the age's max-age.
   */
  public static function sublineElement(BbTicketInterface $ticket): array {
    $element = [];
    $badge = static fn (string|array $part): bool => is_array($part) && ($part['#component'] ?? '') === 'bb_theme:badge';
    $previous = NULL;
    foreach (self::sublineParts($ticket) as $part) {
      if ($previous !== NULL) {
        // Badges stand apart by a space; text parts are joined by middots.
        $element[] = ['#plain_text' => $badge($previous) || $badge($part) ? ' ' : ' · '];
      }
      $previous = $part;
      if (is_array($part)) {
        // On top too, where the plain-text description reads it.
        CacheableMetadata::createFromRenderArray($element)
          ->merge(CacheableMetadata::createFromRenderArray($part))
          ->applyTo($element);
      }
      $element[] = is_array($part) ? $part : ['#plain_text' => $part];
    }
    return $element;
  }

  /**
   * The sub-line's parts in order.
   *
   * The state badge, the environments the ticket was deployed to, the stall
   * badge when the ticket is still, the newest run when it has runs, the type,
   * then creator and age. Assignee and runner are inspector rows.
   *
   * @return list<string|array<string, mixed>>
   *   Plain-text parts, badges as `bb_theme:badge` and the creator's age as a
   *   `bb_theme:time` element.
   */
  private static function sublineParts(BbTicketInterface $ticket): array {
    $parts = self::stateAndDeployments($ticket);
    $stall = (string) $ticket->get('stall_reason')->value;
    if ($stall !== '') {
      $parts[] = [
        '#type' => 'component',
        '#component' => 'bb_theme:badge',
        // A flag beside the state pill: outlined, so it never reads as a state.
        '#props' => [
          'size' => 'lg',
          'outlined' => TRUE,
          'tone' => 'neutral',
          'dot' => FALSE,
          'icon' => self::STALL_ICONS[$stall] ?? '',
        ] + TicketStallReason::badge($stall, TicketStallReason::stamp($ticket)),
      ];
    }
    $run = self::runBadge($ticket);
    if ($run !== []) {
      $parts[] = $run;
    }
    $type = $ticket->get('ticket_type')->entity;
    if ($type !== NULL) {
      $parts[] = Unicode::ucfirst((string) $type->label());
    }
    $owner = $ticket->get('owner_user_id')->entity;
    if ($owner instanceof AccountInterface) {
      $parts[] = 'created by ' . (string) $owner->getDisplayName();
      $parts[] = \Drupal::service(BbDate::class)->age((int) $ticket->get('created')->value);
    }
    return $parts;
  }

  /**
   * The run dot beside the state pill, as RunSign decides it.
   *
   * A run problem names itself in red ("Run stalled 8 h"); a running run
   * pulses green with its duration; any other ticket shows no run badge.
   *
   * @return array<string, mixed>
   *   A `bb_theme:badge` render array, or empty.
   */
  private static function runBadge(BbTicketInterface $ticket): array {
    $runs = \Drupal::service('bb_core.ticket_run_summary')->forTicket($ticket->id());
    $now = \Drupal::time()->getRequestTime();
    $cache = TicketStallReason::cacheability($ticket)
      ->addCacheTags(RunSummary::CACHE['tags'])
      ->addCacheContexts(RunSummary::CACHE['contexts']);
    $build = [];
    $tone = RunSign::tone($ticket, $runs);
    $problem = $tone === 'attention' ? RunSign::headline($ticket, $now) : NULL;
    if ($problem !== NULL) {
      $build = [
        '#type' => 'component',
        '#component' => 'bb_theme:badge',
        '#props' => ['label' => $problem, 'tone' => 'wait'],
      ];
      // "Run stalled 8 h" counts hours.
      $cache->mergeCacheMaxAge(3600);
    }
    elseif ($tone === 'running' && $runs !== NULL) {
      $build = $runs->buildLatest(\Drupal::service(BbDate::class), $now);
      $build['#props'] = ['pulse' => TRUE] + $build['#props'];
    }
    if ($build === []) {
      return [];
    }
    // The run qualifies the state pill: a dot and plain text.
    $build['#props'] = ['dot' => TRUE, 'plain' => TRUE, 'icon' => '', 'run' => TRUE] + $build['#props'];
    $cache->merge(CacheableMetadata::createFromRenderArray($build))->applyTo($build);
    return $build;
  }

  /**
   * The sub-line's first badges: the state, then each deployed environment.
   *
   * @return list<array<string, mixed>>
   *   Badge render arrays.
   */
  private static function stateAndDeployments(BbTicketInterface $ticket): array {
    $parts = [];
    $state = $ticket->get('state')->first();
    $label = $state instanceof StateItemInterface ? (string) ($state->getLabel() ?? $state->getId()) : '';
    if ($label !== '') {
      $parts[] = [
        '#type' => 'component',
        '#component' => 'bb_theme:badge',
        '#props' => [
          'label' => $label,
          'tone' => 'neutral',
          'size' => 'lg',
          'icon' => self::PHASE_ICONS[$ticket->getBbPhase() ?? ''] ?? '',
        ],
      ];
    }
    foreach (\Drupal::service('bb_core.deployment_lookup')->deployedEnvironments($ticket) as $environment) {
      $parts[] = [
        '#type' => 'component',
        '#component' => 'bb_theme:badge',
        '#props' => ['label' => $environment, 'tone' => 'neutral'],
        '#attributes' => new Attribute(['aria-label' => (string) new TranslatableMarkup('Deployed to @environment', ['@environment' => $environment])]),
        // A closed deployment of any project can add one.
        '#cache' => ['tags' => ['bb_ticket_list', 'bb_environment_list']],
      ];
    }
    return $parts;
  }

  /**
   * The summary-band flow: stall badge, then the state chain.
   *
   * A ticket with neither renders no flow region. A ticket with only one
   * fills the slot with that component so callers that read `#component`
   * still see a single child.
   *
   * @return array<string, mixed>
   *   A render array, or empty.
   */
  private function flow(BbTicketInterface $ticket): array {
    $stall = $this->stallBadge($ticket);
    $state = $this->stateFlow($ticket);
    $environments = $this->deploymentLookup->deployedEnvironments($ticket);
    if ($environments !== []) {
      $flow = ['stall' => $stall];
      foreach ($environments as $delta => $environment) {
        $flow['deployment_' . $delta] = [
          '#type' => 'component',
          '#component' => 'bb_theme:badge',
          '#props' => ['label' => $environment, 'tone' => 'neutral'],
          '#attributes' => new Attribute(['aria-label' => (string) $this->t('Deployed to @environment', ['@environment' => $environment])]),
        ];
      }
      $flow['state'] = $state;
      return $flow;
    }
    if ($stall === []) {
      return $state;
    }
    if ($state === []) {
      return $stall;
    }
    return [
      'stall' => $stall,
      'state' => $state,
    ];
  }

  /**
   * The stall badge in the summary-band flow, when the ticket is still.
   *
   * @return array<string, mixed>
   *   A badge render array, or empty.
   */
  private function stallBadge(BbTicketInterface $ticket): array {
    $reason = (string) $ticket->get('stall_reason')->value;
    if ($reason === '') {
      return [];
    }
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:badge',
      '#props' => TicketStallReason::badge($reason, TicketStallReason::stamp($ticket)),
    ];
  }

  /**
   * Builds the workflow state flow when the ticket has one.
   */
  private function stateFlow(BbTicketInterface $ticket): array {
    if ($ticket->get('state')->isEmpty()) {
      return [];
    }
    $workflow = $ticket->getState()->getWorkflow();
    if (!$workflow instanceof WorkflowInterface) {
      return [];
    }
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:state-flow',
      '#props' => [
        'states' => array_keys($workflow->getStates()),
        'current' => (string) $ticket->getState()->getId(),
        'label' => (string) $this->t('Workflow'),
      ],
    ];
  }

  /**
   * Returns the ticket context, if present.
   */
  private function ticket(): ?BbTicketInterface {
    try {
      $entity = $this->getContextValue('entity');
    }
    catch (\Exception) {
      return NULL;
    }
    return $entity instanceof BbTicketInterface ? $entity : NULL;
  }

}
