<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListInputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Reads one ticket with the comments the caller may see.
 */
#[Tool(
  id: 'bakers_ticket_read',
  label: new TranslatableMarkup('Read a ticket'),
  description: new TranslatableMarkup('Returns a ticket’s fields, labels, links, readable blockers, parent, children and the tickets it blocks (identifier, title, state each), its newest readable comments in chronological order, per type when types is given, and facets over its readable comments. Comments replaced by a newer one are left out of both; bakers_comment_read returns them by ID.'),
  operation: ToolOperation::Read,
  permission: 'view bb_ticket',
  input_definitions: [
    'ticket' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Ticket'),
      description: new TranslatableMarkup('Ticket identifier (e.g. BAKERS-15) or UUID.'),
      constraints: ['NotBlank' => []],
    ),
    'newest' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Newest'),
      description: new TranslatableMarkup('How many of the newest readable comments to return in full, 0 or more, per type when types is given; default 2. comment_facets counts all current ones, bakers_comment_read fetches more.'),
      required: FALSE,
    ),
    'types' => new ListInputDefinition(
      label: new TranslatableMarkup('Types'),
      description: new TranslatableMarkup('Only comments of these types, e.g. spec or plan; an unknown type matches none. Empty or absent: every type.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Type'),
        description: new TranslatableMarkup('One comment type.'),
        constraints: ['NotBlank' => []],
      ),
    ),
  ],
  // The ticket fields come from TicketOutputFields.
  output_definitions: [
    'comments' => new ListOutputDefinition(
      label: new TranslatableMarkup('Comments'),
      description: new TranslatableMarkup('The newest readable comments, per type when types is given, oldest first.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Comment'),
        description: new TranslatableMarkup('One comment.'),
        property_definitions: [
          'id' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('UUID'),
            description: new TranslatableMarkup('The comment UUID.'),
          ),
          'type' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Type'),
            description: new TranslatableMarkup('The comment type, e.g. plan or spec.'),
          ),
          'body' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Body'),
            description: new TranslatableMarkup('The Markdown body.'),
            constraints: ['MediaType' => ['type' => 'text/markdown']],
          ),
          'created' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Created'),
            description: new TranslatableMarkup('ISO 8601 creation time.'),
          ),
          'author' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Author'),
            description: new TranslatableMarkup('The author’s display name.'),
          ),
          'replaces' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Replaces'),
            description: new TranslatableMarkup('UUID of the older comment this one replaced; absent when it replaced none.'),
            required: FALSE,
          ),
        ],
      ),
    ),
    'comment_facets' => new MapOutputDefinition(
      label: new TranslatableMarkup('Comment facets'),
      description: new TranslatableMarkup('Counts over all readable, current comments, per type and per author.'),
      property_definitions: [
        'type' => new ListOutputDefinition(
          label: new TranslatableMarkup('Type'),
          description: new TranslatableMarkup('One row per comment type, sorted by value.'),
          item_definition: new MapOutputDefinition(
            label: new TranslatableMarkup('Type facet'),
            description: new TranslatableMarkup('The readable comments of one type.'),
            property_definitions: [
              'value' => new OutputDefinition(
                data_type: 'string',
                label: new TranslatableMarkup('Value'),
                description: new TranslatableMarkup('The comment type.'),
              ),
              'count' => new OutputDefinition(
                data_type: 'integer',
                label: new TranslatableMarkup('Count'),
                description: new TranslatableMarkup('How many readable comments have it.'),
              ),
              'newest' => new OutputDefinition(
                data_type: 'string',
                label: new TranslatableMarkup('Newest'),
                description: new TranslatableMarkup('ISO 8601 creation time of the newest of them.'),
              ),
            ],
          ),
        ),
        'author' => new ListOutputDefinition(
          label: new TranslatableMarkup('Author'),
          description: new TranslatableMarkup('One row per comment author, sorted by value.'),
          item_definition: new MapOutputDefinition(
            label: new TranslatableMarkup('Author facet'),
            description: new TranslatableMarkup('The readable comments of one author.'),
            property_definitions: [
              'value' => new OutputDefinition(
                data_type: 'string',
                label: new TranslatableMarkup('Value'),
                description: new TranslatableMarkup('The comment author.'),
              ),
              'count' => new OutputDefinition(
                data_type: 'integer',
                label: new TranslatableMarkup('Count'),
                description: new TranslatableMarkup('How many readable comments have it.'),
              ),
              'newest' => new OutputDefinition(
                data_type: 'string',
                label: new TranslatableMarkup('Newest'),
                description: new TranslatableMarkup('ISO 8601 creation time of the newest of them.'),
              ),
            ],
          ),
        ),
      ],
    ),
  ],
)]
final class TicketRead extends ToolBase {

  use TicketInputTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $ticket = $this->readableTicket($values['ticket']);
    $newest = (int) ($values['newest'] ?? 2);
    if ($newest < 0) {
      throw new \InvalidArgumentException('newest must be 0 or more.');
    }
    $replaced = array_keys($this->successors($ticket));
    $comments = [];
    foreach ($this->newestComments($ticket, $values['types'] ?? [], $newest, $replaced) as $comment) {
      assert($comment instanceof ContentEntityInterface);
      $comments[] = $this->commentItem($comment);
    }
    return ExecutableResult::success(new TranslatableMarkup('Ticket read.'), $this->ticketOutput($ticket) + [
      'comments' => $comments,
      'comment_facets' => [
        'type' => $this->facet($ticket, 'type', $replaced, static fn (array $values): array => array_combine($values, array_map(strval(...), $values))),
        'author' => $this->facet($ticket, 'author', $replaced, fn (array $uids): array => array_map(
          static fn ($user): string => (string) $user->label(),
          $this->entities()->getStorage('user')->loadMultiple($uids),
        )),
      ],
    ]);
  }

  /**
   * Loads the newest readable comments, per type when types are given.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param array<string> $types
   *   The comment types; none matches every type.
   * @param int $newest
   *   How many comments, per type when types are given.
   * @param array<int> $replaced
   *   The ids of the replaced comments, which are left out.
   *
   * @return array<\Drupal\Core\Entity\EntityInterface>
   *   The comments, oldest first.
   */
  private function newestComments(BbTicketInterface $ticket, array $types, int $newest, array $replaced): array {
    if ($newest === 0) {
      return [];
    }
    $storage = $this->entities()->getStorage('bb_comment');
    // The newest N apply per type: one bounded query per type.
    $ids = [];
    foreach (array_map(static fn ($type): array => [$type], $types) ?: [[]] as $group) {
      $query = $storage->getQuery()->accessCheck(TRUE)->condition('ticket_id', $ticket->id());
      if ($group) {
        $query->condition('type', $group, 'IN');
      }
      if ($replaced) {
        $query->condition('id', $replaced, 'NOT IN');
      }
      $ids += $query->sort('created', 'DESC')->sort('id', 'DESC')->range(0, $newest)->execute();
    }
    return $ids ? $storage->loadMultiple($storage->getQuery()->accessCheck(TRUE)
      ->condition('id', $ids, 'IN')
      ->sort('created')
      ->sort('id')
      ->execute()) : [];
  }

  /**
   * Counts the ticket's readable comments per value of one field.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param string $field
   *   The comment field to group by.
   * @param array<int> $replaced
   *   The ids of the replaced comments, which are left out.
   * @param callable(array<int|string>): array<int|string, string> $labels
   *   Maps the stored values to their labels, keyed by stored value.
   *
   * @return list<array{value: string, count: int, newest: string}>
   *   One row per label, sorted by label.
   */
  private function facet(BbTicketInterface $ticket, string $field, array $replaced, callable $labels): array {
    // Aggregates over the access-checked rows only; no body is loaded.
    $query = $this->entities()->getStorage('bb_comment')->getAggregateQuery()->accessCheck(TRUE)
      ->condition('ticket_id', $ticket->id())
      ->groupBy($field)
      ->aggregate('id', 'COUNT')
      ->aggregate('created', 'MAX');
    if ($replaced) {
      $query->condition('id', $replaced, 'NOT IN');
    }
    /** @var list<array<string, int|string>> $groups */
    $groups = $query->execute();
    assert(is_array($groups));
    $names = $labels(array_column($groups, $field));
    $rows = [];
    foreach ($groups as $group) {
      $value = $names[$group[$field]] ?? '';
      $rows[$value]['value'] = $value;
      $rows[$value]['count'] = ($rows[$value]['count'] ?? 0) + (int) $group['id_count'];
      $rows[$value]['created'] = max($rows[$value]['created'] ?? 0, (int) $group['created_max']);
    }
    ksort($rows, SORT_STRING);
    return array_values(array_map(static fn (array $row): array => [
      'value' => $row['value'],
      'count' => $row['count'],
      'newest' => date('c', $row['created']),
    ], $rows));
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // Ticket and comment access depend on the values; doExecute() checks both.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
