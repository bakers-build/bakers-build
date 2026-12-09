<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Deployment\DeploymentLookup;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Run\RunSummary;
use Drupal\bb_core\Time\BbDate;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A closed ticket's Result: runs, AI usage, time, and where it was delivered.
 *
 * Counts only the runs the reader may view. An open ticket has no Result.
 */
#[Source(
  id: 'bb_ticket_result',
  label: new TranslatableMarkup('[bakers.build] Ticket result'),
  description: new TranslatableMarkup("A closed ticket's runs, AI usage and time, with its merge request and deployments."),
  prop_types: ['slot'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_ticket', label: new TranslatableMarkup('Ticket'), required: TRUE),
  ],
)]
final class BbTicketResultSource extends SourcePluginBase implements ContainerFactoryPluginInterface {

  /**
   * Loads the runs.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * Formats durations.
   */
  protected BbDate $date;

  /**
   * Finds the deployments that carried the ticket.
   */
  protected DeploymentLookup $deployments;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->date = $container->get(BbDate::class);
    $instance->deployments = $container->get(DeploymentLookup::class);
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
    if (!$ticket instanceof BbTicketInterface || !$ticket->isClosed()) {
      return [];
    }
    $cache = CacheableMetadata::createFromObject($ticket)
      ->addCacheTags(RunSummary::CACHE['tags'])
      ->addCacheContexts(RunSummary::CACHE['contexts']);
    $runs = $this->runTotals($ticket);
    $tiles = [
      $this->tile(
        (string) $this->t('Runs'),
        (string) $runs['count'],
        (string) $this->t('runs'),
        implode(' · ', array_filter([
          $runs['failed'] > 0 ? (string) $this->t('@count failed', ['@count' => $runs['failed']]) : '',
          $runs['seconds'] > 0 ? $this->date->effort($runs['seconds']) : '',
        ])),
        'bb_run.state',
      ),
      $this->tile(
        (string) $this->t('AI usage'),
        self::tokens($runs['tokens']),
        (string) $this->t('tokens'),
        '',
        'bb_run.tokens',
      ),
      $this->tile(
        (string) $this->t('Time'),
        $this->effort($ticket, 'time_logged'),
        '',
        ($estimate = $this->effort($ticket, 'time_estimate')) === '—' ? '' : (string) $this->t('of @estimate estimate', ['@estimate' => $estimate]),
        'bb_ticket.time_logged',
      ),
    ];
    $content = [
      [
        '#type' => 'component',
        '#component' => 'bb_theme:zone',
        '#props' => ['inset' => 'none', 'gap' => 'none', 'columns' => 3],
        '#slots' => ['content' => $tiles],
      ],
    ];
    $delivered = $this->delivered($ticket);
    if ($delivered !== []) {
      $content[] = [
        '#type' => 'component',
        '#component' => 'bb_theme:zone',
        '#props' => ['inset' => 'none', 'gap' => 'sm', 'direction' => 'row'],
        '#slots' => ['content' => $delivered],
      ];
    }
    $build = [
      '#type' => 'component',
      '#component' => 'bb_theme:zone',
      '#props' => ['inset' => 'none', 'gap' => 'sm', 'columns' => 1],
      '#slots' => ['heading' => ['#plain_text' => (string) $this->t('Result')], 'content' => $content],
    ];
    $cache->applyTo($build);
    return $build;
  }

  /**
   * The readable runs' count, failures, active time and tokens.
   *
   * @return array{count: int, failed: int, seconds: int, tokens: int}
   *   The totals.
   */
  private function runTotals(BbTicketInterface $ticket): array {
    $storage = $this->entityTypeManager->getStorage('bb_run');
    $sums = $storage->getAggregateQuery()
      ->accessCheck(TRUE)
      ->condition('ticket_id', $ticket->id())
      ->aggregate('id', 'COUNT')
      ->aggregate('duration_s', 'SUM')
      ->aggregate('tokens', 'SUM')
      ->execute()[0] ?? [];
    $failed = (int) $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('ticket_id', $ticket->id())
      ->condition('state', 'failed')
      ->count()
      ->execute();
    return [
      'count' => (int) ($sums['id_count'] ?? 0),
      'failed' => $failed,
      'seconds' => (int) ($sums['duration_s_sum'] ?? 0),
      'tokens' => (int) ($sums['tokens_sum'] ?? 0),
    ];
  }

  /**
   * The merge request and the environments the ticket was deployed to.
   *
   * @return list<array<string, mixed>>
   *   Text parts; empty when the ticket names neither.
   */
  private function delivered(BbTicketInterface $ticket): array {
    $parts = [];
    $links = $ticket->get('links')->access('view') ? $ticket->get('links')->getValue() : [];
    foreach ($links as $link) {
      $uri = (string) ($link['uri'] ?? '');
      if (preg_match('#/(pull|merge_requests)/\d+#', $uri) === 1) {
        $parts[] = $this->text((string) $this->t('Delivered with'));
        $parts[] = $this->text((string) ($link['title'] ?: $uri), $uri);
        break;
      }
    }
    $environments = $this->deployments->deployedEnvironments($ticket);
    if ($environments !== []) {
      $parts[] = $this->text((string) $this->t('deployed to @environments', ['@environments' => implode(', ', $environments)]));
    }
    return $parts;
  }

  /**
   * One kpi tile.
   *
   * @return array<string, mixed>
   *   The `bb_theme:stat-tile` render array.
   */
  private function tile(string $label, string $value, string $unit, string $detail, string $source): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:stat-tile',
      '#props' => [
        'label' => $label,
        'value' => $value,
        'unit' => $unit,
        'detail' => $detail,
        'source' => $source,
        'size' => 'kpi',
      ],
    ];
  }

  /**
   * One meta text, linked when given a URL.
   *
   * @return array<string, mixed>
   *   The `bb_theme:text` render array.
   */
  private function text(string $text, ?string $href = NULL): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:text',
      '#props' => ['text' => $text, 'as' => 'span', 'size' => 'meta'] + ($href === NULL ? ['tone' => 'faint'] : ['href' => $href]),
    ];
  }

  /**
   * A time field as effort, a dash when unset or absent (Spent is bb_track's).
   */
  private function effort(BbTicketInterface $ticket, string $field): string {
    $seconds = $ticket->hasField($field) ? $ticket->get($field)->value : NULL;
    return $seconds === NULL || $seconds === '' ? '—' : $this->date->effort((int) $seconds);
  }

  /**
   * A token count as people read it: "1.6 M", "320 k", "800".
   */
  private static function tokens(int $tokens): string {
    return match (TRUE) {
      $tokens >= 1000000 => rtrim(rtrim(number_format($tokens / 1000000, 1), '0'), '.') . ' M',
      $tokens >= 1000 => (string) round($tokens / 1000) . ' k',
      default => (string) $tokens,
    };
  }

}
