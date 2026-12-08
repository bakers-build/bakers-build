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
 * reader may view; its document is the newest such comment. The one place
 * that decides it: the ticket's computed `documents` field, the Documents
 * block and `bakers ui` (through that field) all read it here.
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
   * Request memo of the documents per ticket id.
   *
   * @var array<int|string, array<string, int>>
   */
  private array $memo = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly RequestStack $requestStack,
  ) {}

  /**
   * The document kinds in display order, with their labels.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Label per comment type.
   */
  public static function labels(): array {
    // The newest handoff summary first: it states where the ticket stands;
    // then the acceptance index it is measured against.
    return [
      'summary' => new TranslatableMarkup('Summary'),
      'acceptance' => new TranslatableMarkup('Acceptance'),
      'spec' => new TranslatableMarkup('Spec'),
      'plan' => new TranslatableMarkup('Plan'),
      'test' => new TranslatableMarkup('Test plan'),
    ];
  }

  /**
   * The newest readable comment id per kind the ticket has, in display order.
   *
   * @return array<string, int>
   *   Comment id per comment type.
   */
  public function newest(int|string $ticket_id): array {
    if (!isset($this->memo[$ticket_id])) {
      $storage = $this->entityTypeManager->getStorage('bb_comment');
      $this->memo[$ticket_id] = [];
      foreach (array_keys(self::labels()) as $kind) {
        $ids = $storage->getQuery()
          ->accessCheck(TRUE)
          ->condition('ticket_id', $ticket_id)
          ->condition('status', 1)
          ->condition('type', $kind)
          ->sort('created', 'DESC')
          ->sort('id', 'DESC')
          ->range(0, 1)
          ->execute();
        if ($ids !== []) {
          $this->memo[$ticket_id][$kind] = (int) reset($ids);
        }
      }
    }
    return $this->memo[$ticket_id];
  }

  /**
   * The kinds the ticket has, in display order.
   *
   * @return string[]
   *   Comment types.
   */
  public function kinds(int|string $ticket_id): array {
    return array_keys($this->newest($ticket_id));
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
