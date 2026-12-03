<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Field\FieldFormatter;

use Drupal\bb_core\Claim\TicketStallReason;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Run\RunSummary;
use Drupal\bb_core\Run\TicketRunSummary;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The ticket column: title and stall above identifier, creator and runs.
 *
 * One `stack` cell of bb_theme:table, so the facts sit on the two lines the
 * ticket list shows; each part is a cell the other ticket formatters use too.
 */
#[FieldFormatter(
  id: 'bb_ticket_cell',
  label: new TranslatableMarkup('Table cell: ticket'),
  description: new TranslatableMarkup("The ticket's title, stall reason, identifier, creator and runs summary on two lines, in a bb_theme:table cell."),
  field_types: ['string'],
)]
final class TicketCellFormatter extends FormatterBase {

  use TicketCellRenderTrait;

  /**
   * Computes the runs summary.
   */
  protected TicketRunSummary $runSummary;

  /**
   * The page's runs summaries, keyed by ticket id.
   *
   * @var array<int, \Drupal\bb_core\Run\RunSummary>
   */
  protected array $summaries = [];

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->runSummary = $container->get('bb_core.ticket_run_summary');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * Reads the runs summaries of the page in one query.
   */
  public function prepareView(array $entities_items): void {
    $ids = [];
    foreach ($entities_items as $items) {
      $ticket = $items->getEntity();
      if (!$ticket->isNew()) {
        $ids[] = $ticket->id();
      }
    }
    $this->summaries = $this->runSummary->forTickets($ids) + $this->summaries;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int, array<string, mixed>>
   *   The ticket cell, or nothing for an unsaved ticket.
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $ticket = $items->getEntity();
    if (!$ticket instanceof BbTicketInterface || $ticket->isNew()) {
      return [];
    }
    $url = $ticket->toUrl()->toString();
    $cache = CacheableMetadata::createFromObject($ticket);

    $headline = [['kind' => 'link', 'value' => (string) $items->value, 'url' => $url]];
    $reason = (string) $ticket->get('stall_reason')->value;
    if ($reason !== '') {
      $headline[] = ['kind' => 'badge'] + TicketStallReason::badge($reason, $ticket->getFrozenAt());
      $cache = $cache->merge(TicketStallReason::cacheability($ticket)->addCacheContexts(['user']));
    }

    $meta = [['kind' => 'link', 'value' => $ticket->getIdentifier(), 'url' => $url, 'mono' => TRUE]];
    $owner = $ticket->get('owner_user_id')->entity;
    if ($owner instanceof UserInterface && !$owner->isAnonymous()) {
      $meta[] = [
        'kind' => 'text',
        'value' => (string) new TranslatableMarkup('by @name', ['@name' => $owner->getDisplayName()]),
        'emphasis' => 'faint',
      ];
      $cache->addCacheableDependency($owner);
    }
    $summary = $this->summaries[(int) $ticket->id()] ?? $this->runSummary->forTicket($ticket->id());
    if ($summary !== NULL && $summary->count > 0) {
      $meta[] = ['kind' => 'badge'] + $summary->badge();
      $build = $summary->build();
      $cache->addCacheTags(RunSummary::CACHE['tags'])
        ->addCacheContexts(RunSummary::CACHE['contexts'])
        ->mergeCacheMaxAge($build['#cache']['max-age'] ?? Cache::PERMANENT);
    }

    $element = $this->cellElement(['kind' => 'stack', 'lines' => [$headline, $meta]]);
    $cache->applyTo($element);
    return [0 => $element];
  }

}
