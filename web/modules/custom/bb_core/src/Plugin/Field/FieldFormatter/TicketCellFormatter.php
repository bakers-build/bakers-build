<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Field\FieldFormatter;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Ticket\ReadyToTestLabel;
use Drupal\bb_core\Time\BbDate;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The ticket column: title above identifier, age and creator.
 *
 * One `stack` cell of bb_theme:table, so the facts sit on the two lines the
 * ticket list shows; each part is a cell the other ticket formatters use too.
 */
#[FieldFormatter(
  id: 'bb_ticket_cell',
  label: new TranslatableMarkup('Table cell: ticket'),
  description: new TranslatableMarkup("The ticket's title, identifier, age and creator on two lines, in a bb_theme:table cell."),
  field_types: ['string'],
)]
final class TicketCellFormatter extends FormatterBase {

  use TicketCellRenderTrait;

  /**
   * Formats the creation time.
   */
  protected BbDate $date;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->date = $container->get(BbDate::class);
    return $instance;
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

    // The stall reason is not a badge here: frozen and blocked are chips in
    // the state column, a runner problem stands in the runner line
    // (BAKERS-466).
    $headline = [['kind' => 'link', 'value' => (string) $items->value, 'url' => $url]];
    if (ReadyToTestLabel::has($ticket)) {
      $headline[] = ['kind' => 'badge', 'label' => ReadyToTestLabel::NAME, 'tone' => 'neutral'];
    }

    // "BB-142 · created 5 days ago by Name"; the run state is the run sign's.
    $meta = [['kind' => 'link', 'value' => $ticket->getIdentifier(), 'url' => $url, 'mono' => TRUE]];
    $created = (int) $ticket->get('created')->value;
    $owner = $ticket->get('owner_user_id')->entity;
    $by = $owner instanceof UserInterface && !$owner->isAnonymous() ? $owner->getDisplayName() : NULL;
    $age = $this->date->label($created);
    $meta[] = [
      'kind' => 'text',
      'value' => (string) ($by === NULL
        ? new TranslatableMarkup('· created @age', ['@age' => $age])
        : new TranslatableMarkup('· created @age by @name', ['@age' => $age, '@name' => $by])),
      'emphasis' => 'faint',
    ];
    if ($owner instanceof UserInterface) {
      $cache->addCacheableDependency($owner);
    }
    $cache->mergeCacheMaxAge($this->date->time($created)['#cache']['max-age'] ?? Cache::PERMANENT);

    $element = $this->cellElement(['kind' => 'stack', 'lines' => [$headline, $meta]]);
    $cache->applyTo($element);
    return [0 => $element];
  }

}
