<?php

declare(strict_types=1);

namespace Drupal\bb_core\Ticket;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Which document kinds a ticket has, and which one the reader opened.
 *
 * A kind exists when the ticket has a published comment of that type the
 * reader may view. The Documents block offers only those kinds.
 */
final class TicketDocuments {

  /**
   * The query parameter that selects a kind.
   */
  public const string PARAMETER = 'document';

  /**
   * The cache contexts of the kinds and the selection.
   */
  public const array CACHE_CONTEXTS = ['user', 'url.query_args:' . self::PARAMETER];

  /**
   * Request memo of the kinds per ticket id.
   *
   * @var array<int|string, string[]>
   */
  private array $memo = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly RequestStack $requestStack,
  ) {}

  /**
   * The document kinds in display order, with their labels.
   *
   * The keys match the Documents view's type filter.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Label per comment type.
   */
  public static function labels(): array {
    // The newest handoff summary first: it states where the ticket stands.
    return [
      'summary' => new TranslatableMarkup('Summary'),
      'spec' => new TranslatableMarkup('Spec'),
      'plan' => new TranslatableMarkup('Plan'),
      'test' => new TranslatableMarkup('Test plan'),
      'acceptance' => new TranslatableMarkup('Acceptance'),
      'review' => new TranslatableMarkup('Review'),
    ];
  }

  /**
   * The kinds the ticket has, in display order.
   *
   * @return string[]
   *   Comment types.
   */
  public function kinds(int|string $ticket_id): array {
    if (!isset($this->memo[$ticket_id])) {
      $groups = $this->entityTypeManager->getStorage('bb_comment')->getAggregateQuery()
        ->accessCheck(TRUE)
        ->condition('ticket_id', $ticket_id)
        ->condition('status', 1)
        ->condition('type', array_keys(self::labels()), 'IN')
        ->groupBy('type')
        ->execute();
      $present = array_column($groups, 'type');
      $this->memo[$ticket_id] = array_values(array_filter(array_keys(self::labels()), static fn (string $kind): bool => in_array($kind, $present, TRUE)));
    }
    return $this->memo[$ticket_id];
  }

  /**
   * The kind the reader opened, else the first the ticket has.
   */
  public function active(int|string $ticket_id): ?string {
    $kinds = $this->kinds($ticket_id);
    $asked = (string) $this->requestStack->getCurrentRequest()?->query->get(self::PARAMETER, '');
    return in_array($asked, $kinds, TRUE) ? $asked : ($kinds[0] ?? NULL);
  }

}
