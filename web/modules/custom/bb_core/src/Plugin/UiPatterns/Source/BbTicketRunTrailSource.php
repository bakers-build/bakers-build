<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbRun;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Run\RunSummary;
use Drupal\bb_core\Run\TicketRunSummary;
use Drupal\bb_core\Time\BbDate;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The ticket's Runs overview: "+N earlier", then its two newest runs.
 *
 * Counts only the runs the reader may view. A reader who may view every run is
 * told "No runs yet"; any other reader who sees no run gets nothing, so the
 * zone stays hidden.
 */
#[Source(
  id: 'bb_ticket_run_trail',
  label: new TranslatableMarkup('[bakers.build] Ticket run trail'),
  description: new TranslatableMarkup('The newest runs of the ticket as a trail, led by the count of earlier runs.'),
  prop_types: ['slot'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_ticket', label: new TranslatableMarkup('Ticket'), required: TRUE),
  ],
)]
final class BbTicketRunTrailSource extends SourcePluginBase implements ContainerFactoryPluginInterface {

  /**
   * How many runs the trail names one by one.
   */
  private const int SHOWN = 2;

  /**
   * Loads the runs.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * Formats times and durations.
   */
  protected BbDate $date;

  /**
   * Says whether "No runs yet" is true for this reader.
   */
  protected TicketRunSummary $runSummary;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->date = $container->get('bb_core.date');
    $instance->runSummary = $container->get('bb_core.ticket_run_summary');
    return $instance;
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
    $storage = $this->entityTypeManager->getStorage('bb_run');
    // Newest first, as the Run history orders them.
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('ticket_id', $ticket->id())
      ->sort('created', 'DESC')
      ->sort('id', 'DESC')
      ->execute();
    $build = ['#cache' => RunSummary::CACHE];
    if ($ids === []) {
      return $this->runSummary->forTicket($ticket->id())?->count === 0 ? $build + [
        '#type' => 'component',
        '#component' => 'bb_theme:empty-state',
        '#props' => ['message' => (string) $this->t('No runs yet'), 'icon' => 'run', 'compact' => TRUE],
      ] : $build;
    }
    $ids = array_values($ids);
    /** @var \Drupal\bb_core\Entity\BbRun[] $runs */
    $runs = $storage->loadMultiple(array_slice($ids, 0, self::SHOWN));
    $earlier = array_slice($ids, self::SHOWN);

    $items = [];
    if ($earlier !== []) {
      // One row: when the oldest started and what all of them spent.
      $sums = $storage->getAggregateQuery()
        ->accessCheck(TRUE)
        ->condition('id', $earlier, 'IN')
        ->aggregate('created', 'MIN')
        ->aggregate('duration_s', 'SUM')
        ->aggregate('tokens', 'SUM')
        ->execute()[0] ?? [];
      $items[] = [
        'title' => (string) new TranslatableMarkup('+@count earlier', ['@count' => count($earlier)]),
        'meta' => $this->meta([
          (string) new TranslatableMarkup('since @time', ['@time' => $this->date->label((int) ($sums['created_min'] ?? 0))]),
          ...$this->footprint((int) ($sums['duration_s_sum'] ?? 0), (int) ($sums['tokens_sum'] ?? 0)),
        ]),
      ];
    }
    foreach (array_reverse($runs) as $run) {
      $items[] = $this->step($run);
    }
    return $build + [
      '#type' => 'component',
      '#component' => 'bb_theme:trail',
      '#props' => [
        'label' => (string) new TranslatableMarkup('Newest runs'),
        'items' => $items,
      ],
    ];
  }

  /**
   * One run as a trail step: "Working · failed", and when and how long.
   *
   * @return array<string, string>
   *   The step.
   */
  private function step(BbRun $run): array {
    $state = (string) $run->get('state')->value;
    $from = (string) $run->get('state_at_start')->value;
    $started = (int) $run->get('started_at')->value;
    $step = [
      'title' => ucfirst($from !== '' ? $from . ' · ' . $state : $state),
      'tone' => BbRun::STATE_MARKS[$state][1] ?? 'neutral',
      'url' => $run->toUrl()->toString(),
    ];
    if ($state === 'running' || $state === 'claimed') {
      $args = [
        '@time' => $started > 0 ? $this->date->label($started) : '',
        '@conductor' => $run->get('conductor_id')->entity?->label(),
      ];
      $step['meta'] = match (TRUE) {
        $started === 0 => '',
        $args['@conductor'] === NULL => (string) new TranslatableMarkup('started @time', ['@time' => $args['@time']]),
        default => (string) new TranslatableMarkup('started @time on @conductor', $args),
      };
      return $step;
    }
    $step['meta'] = $this->meta([
      $started > 0 ? $this->date->label($started) : '',
      ...$this->footprint((int) $run->get('duration_s')->value, (int) $run->get('tokens')->value),
    ]);
    return $step;
  }

  /**
   * Duration and tokens, each only when measured.
   *
   * @return string[]
   *   "34 min" and "420k tokens", or empty parts.
   */
  private function footprint(int $seconds, int $tokens): array {
    return [
      $seconds > 0 ? $this->date->duration($seconds) : '',
      $tokens > 0 ? (string) new TranslatableMarkup('@countk tokens', ['@count' => max(1, (int) round($tokens / 1000))]) : '',
    ];
  }

  /**
   * Joins the non-empty parts with a middle dot.
   *
   * @param string[] $parts
   *   The parts.
   */
  private function meta(array $parts): string {
    return implode(' · ', array_filter($parts, static fn (string $part): bool => $part !== ''));
  }

}
