<?php

declare(strict_types=1);

namespace Drupal\bb_track\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Plugin\tool\Tool\PagedQueryTrait;
use Drupal\bb_core\Plugin\tool\Tool\ProjectInputTrait;
use Drupal\bb_core\Plugin\tool\Tool\TicketInputTrait;
use Drupal\bb_track\Entity\Worklog;
use Drupal\bb_track\Statistics\BillingReport;
use Drupal\bb_track\WorkTimeRules;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\user\UserInterface;

/**
 * Reads everyone's booked time on the projects the caller may read.
 */
#[Tool(
  id: 'bakers_worklog_report',
  label: new TranslatableMarkup('Report booked worklogs'),
  description: new TranslatableMarkup('Returns the booked worklogs (recorded or approved, not voided) of every person on the projects you can read, between two civil dates (at most 378 days), by date. project narrows to one readable project. No descriptions or billing data; add up the seconds yourself.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'from' => new InputDefinition('string', new TranslatableMarkup('From'), new TranslatableMarkup('First civil date, Y-m-d.')),
    'to' => new InputDefinition('string', new TranslatableMarkup('To'), new TranslatableMarkup('Last civil date, Y-m-d, inclusive.')),
    'project' => new InputDefinition('string', new TranslatableMarkup('Project'), new TranslatableMarkup('Project key or UUID; default every readable project.'), required: FALSE),
    'limit' => new InputDefinition('integer', new TranslatableMarkup('Limit'), new TranslatableMarkup('Rows per page, 1 to 50; default 50.'), required: FALSE),
    'offset' => new InputDefinition('integer', new TranslatableMarkup('Offset'), new TranslatableMarkup('Rows to skip; use next_offset of the previous page.'), required: FALSE),
  ],
  output_definitions: [
    'worklogs' => new ListOutputDefinition(
      label: new TranslatableMarkup('Worklogs'),
      description: new TranslatableMarkup('The page, by date, then creation.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Worklog'),
        description: new TranslatableMarkup('One booked worklog.'),
        property_definitions: [
          'id' => new OutputDefinition('string', new TranslatableMarkup('UUID'), new TranslatableMarkup('Worklog UUID.')),
          'date' => new OutputDefinition('string', new TranslatableMarkup('Date'), new TranslatableMarkup('Civil date, Y-m-d.')),
          'seconds' => new OutputDefinition('integer', new TranslatableMarkup('Seconds'), new TranslatableMarkup('Duration.')),
          'state' => new OutputDefinition('string', new TranslatableMarkup('State'), new TranslatableMarkup('recorded or approved.')),
          'project' => new MapOutputDefinition(new TranslatableMarkup('Project'), new TranslatableMarkup('uuid, key and name.')),
          'ticket' => new MapOutputDefinition(new TranslatableMarkup('Ticket'), new TranslatableMarkup('uuid, identifier and title, or null when none or unreadable.'), nullable: TRUE),
          'person' => new MapOutputDefinition(new TranslatableMarkup('Person'), new TranslatableMarkup('uuid and name.')),
        ],
      ),
    ),
    'next_offset' => new OutputDefinition('integer', new TranslatableMarkup('Next offset'), new TranslatableMarkup('Offset of the next page, or null on the last page.'), nullable: TRUE),
  ],
)]
final class WorklogReport extends ToolBase {

  use TicketInputTrait;
  use ProjectInputTrait;
  use PagedQueryTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $from = WorkTimeRules::date($values['from']);
    $to = WorkTimeRules::date($values['to']);
    if ($to < $from || (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days > 377) {
      throw new \InvalidArgumentException('Select at most 378 civil dates, in order.');
    }
    $projects = $this->readableProjects($values['project'] ?? NULL);
    $rows = [];
    $next = NULL;
    if ($projects !== []) {
      $storage = $this->entities()->getStorage('bb_track_worklog');
      // Worklog access is per owner or lead (WorklogScope); the readable
      // project set above is this tool's boundary.
      $query = $storage->getQuery()->accessCheck(FALSE)
        ->condition('project_id', array_keys($projects), 'IN')
        ->condition('state', BillingReport::STATES, 'IN')
        ->condition('voided', 0)
        ->condition('work_date', [$from, $to], 'BETWEEN')
        ->sort('work_date')->sort('id');
      [$ids, $next] = $this->page($query, $values, 50);
      foreach ($storage->loadMultiple($ids) as $entry) {
        assert($entry instanceof Worklog);
        $rows[] = $this->row($entry, $projects[$entry->get('project_id')->target_id]);
      }
    }
    return ExecutableResult::success(new TranslatableMarkup('@count worklogs.', ['@count' => count($rows)]), [
      'worklogs' => $rows,
      'next_offset' => $next,
    ]);
  }

  /**
   * The named readable project, else all the caller reads, as ProjectList.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbProjectInterface>
   *   Readable projects keyed by id.
   *
   * @throws \InvalidArgumentException
   */
  private function readableProjects(?string $project): array {
    if (!empty($project)) {
      $entity = $this->readableProject($project);
      return [$entity->id() => $entity];
    }
    $storage = $this->entities()->getStorage('bb_project');
    $ids = $storage->getQuery()->accessCheck(TRUE)->execute();
    return array_filter(
      $storage->loadMultiple($ids),
      fn ($project) => $project instanceof BbProjectInterface && $project->access('view', $this->currentUser),
    );
  }

  /**
   * One report row: no description, billing or source data.
   *
   * @return array<string, mixed>
   *   The row.
   */
  private function row(Worklog $entry, BbProjectInterface $project): array {
    $ticket = $entry->get('ticket_id')->entity;
    $owner = $entry->get('owner_user_id')->entity;
    return [
      'id' => $entry->uuid(),
      'date' => $entry->get('work_date')->value,
      'seconds' => (int) $entry->get('duration_seconds')->value,
      'state' => $entry->get('state')->value,
      'project' => ['uuid' => $project->uuid(), 'key' => $project->getKey(), 'name' => $project->label()],
      'ticket' => $ticket instanceof ContentEntityInterface && $ticket->access('view', $this->currentUser) ? [
        'uuid' => $ticket->uuid(),
        'identifier' => $ticket->get('identifier')->value,
        'title' => $ticket->label(),
      ] : NULL,
      'person' => [
        'uuid' => $owner?->uuid(),
        'name' => $owner instanceof UserInterface ? $owner->getDisplayName() : NULL,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // The readable project set in doExecute() narrows the rows.
    $access = AccessResult::allowedIf($account->isAuthenticated())->cachePerUser();
    return $return_as_object ? $access : $access->isAllowed();
  }

}
