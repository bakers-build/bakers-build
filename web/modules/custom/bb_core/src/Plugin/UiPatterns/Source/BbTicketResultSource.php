<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Deployment\DeploymentLookup;
use Drupal\bb_core\Entity\BbCommentInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Run\RunSummary;
use Drupal\bb_core\Time\BbDate;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A closed ticket's Result: runs, AI usage, time, rating, and delivery.
 *
 * Counts only the runs the reader may view. An open ticket has no Result.
 */
#[Source(
  id: 'bb_ticket_result',
  label: new TranslatableMarkup('[bakers.build] Ticket result'),
  description: new TranslatableMarkup("A closed ticket's runs, AI usage, time and rating, with its merge request and deployments."),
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
      ->addCacheContexts(RunSummary::CACHE['contexts'])
      // The rater is the newest retro comment's author.
      ->addCacheTags(['bb_comment_list']);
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
      ),
      $this->tile(
        (string) $this->t('AI usage'),
        self::tokens($runs['tokens']),
        (string) $this->t('tokens'),
        '',
      ),
      $this->tile(
        (string) $this->t('Time'),
        $this->effort($ticket, 'time_logged'),
        '',
        ($estimate = $this->effort($ticket, 'time_estimate')) === '—' ? '' : (string) $this->t('of @estimate estimate', ['@estimate' => $estimate]),
      ),
      $this->ratingTile($ticket),
    ];
    $content = [
      [
        '#type' => 'component',
        '#component' => 'bb_theme:zone',
        '#props' => ['inset' => 'none', 'gap' => 'none', 'columns' => 1, 'direction' => 'band'],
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
  private function tile(string $label, string $value, string $unit, string $detail): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:stat-tile',
      '#props' => [
        'label' => $label,
        'value' => $value,
        'unit' => $unit,
        'detail' => $detail,
        // Required by the tile; a ticket's Result names no field path.
        'source' => '',
        'size' => 'kpi',
        'grouped' => TRUE,
      ],
    ];
  }

  /**
   * The rating tile: "4 of 5" by the newest retro's author, or "Not rated".
   *
   * @return array<string, mixed>
   *   The `bb_theme:stat-tile` render array.
   */
  private function ratingTile(BbTicketInterface $ticket): array {
    $score = NULL;
    foreach ($ticket->get('metrics') as $metric) {
      if ($metric->get('name')->getValue() === 'job_rating.score') {
        $score = (float) $metric->get('value')->getValue();
      }
    }
    if ($score === NULL) {
      return $this->tile((string) $this->t('Rating'), '—', '', (string) $this->t('Not rated'));
    }
    $rater = $this->rater($ticket);
    return $this->tile(
      (string) $this->t('Rating'),
      (string) round($score, 1),
      (string) $this->t('of 5'),
      $rater === NULL ? '' : (string) $this->t('by @name', ['@name' => $rater]),
    );
  }

  /**
   * The display name of the newest readable retro comment's author.
   *
   * Metrics store no author; the retro carries the rating's reason.
   */
  private function rater(BbTicketInterface $ticket): ?string {
    $ids = $this->entityTypeManager->getStorage('bb_comment')->getQuery()
      ->accessCheck(TRUE)
      ->condition('ticket_id', $ticket->id())
      ->condition('type', 'retro')
      ->sort('created', 'DESC')
      ->sort('id', 'DESC')
      ->range(0, 1)
      ->execute();
    $comment = $ids === [] ? NULL : $this->entityTypeManager->getStorage('bb_comment')->load(reset($ids));
    $author = $comment instanceof BbCommentInterface ? $comment->getOwner() : NULL;
    return $author instanceof AccountInterface ? (string) $author->getDisplayName() : NULL;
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
