<?php

declare(strict_types=1);

namespace Drupal\bb_core\Ticket;

use Drupal\Component\Utility\Unicode;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Claim\TicketStallReason;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\EnvVars;
use Drupal\bb_core\Inspector\InspectorRows;
use Drupal\bb_core\Run\RunSummary;
use Drupal\bb_core\Run\TicketRunSummary;
use Drupal\bb_core\Time\BbDate;

/**
 * Formats read-only ticket properties for the inspector list.
 */
final class TicketInspectorRows extends InspectorRows {

  /**
   * Inspector fields in display order, keyed by field name.
   */
  public const array FIELDS = [
    'stall_reason' => 'Stall',
    'assignee_user_id' => 'Assignee',
    'reviewers' => 'Reviewers',
    'conductor_id' => 'Runner',
    'priority' => 'Priority',
    'ticket_type' => 'Type',
    'recipe' => 'Recipe',
    'labels' => 'Labels',
    'milestone_id' => 'Milestone',
    'owner_user_id' => 'Created by',
    'runs' => 'Runs',
    'time_estimate' => 'Estimate',
    'time_logged' => 'Spent',
    'branch_name' => 'Branch',
    'base_branch' => 'Base branch',
    'environments' => 'Environments',
    'env_vars' => 'Env vars',
    'parent_id' => 'Parent',
    'blocked_by' => 'Blocked by',
    'origin' => 'Origin',
    'referenced_tickets' => 'Referenced',
  ];

  public function __construct(
    private readonly BbDate $date,
    private readonly TicketRunSummary $runSummary,
  ) {}

  /**
   * Ticket-relation fields rendered as linked chips.
   */
  private const array RELATIONS = [
    'parent_id',
    'blocked_by',
    'referenced_tickets',
  ];

  /**
   * Builds the rail's `items` array.
   *
   * @return array<string, array<string, mixed>>
   *   One `list` item per field, in the order the scene fixes.
   */
  public function build(BbTicketInterface $ticket): array {
    return $this->buildRows($ticket, self::FIELDS);
  }

  /**
   * {@inheritdoc}
   */
  protected function fieldRow(FieldableEntityInterface $entity, string $field, string $label): array {
    assert($entity instanceof BbTicketInterface);
    if ($field === 'env_vars') {
      if (!$entity->get('effective_env_vars')->access('view')) {
        return $this->row($label, $this->dash());
      }
      return $this->envVars($entity);
    }
    if ($field === 'runs') {
      return $this->runsRow($label, $entity);
    }
    if ($field === 'owner_user_id') {
      return $this->createdByRow($label, $entity);
    }
    if (in_array($field, self::RELATIONS, TRUE)) {
      return $this->relationRow($label, $entity, $field);
    }
    $value = match ($field) {
      // The label the editable picker shows: "Medium", not "P2".
      'priority' => $this->text((string) ($entity->getFieldDefinition('priority')->getSetting('allowed_values')[$entity->getPriority() ?? ''] ?? '')),
      'time_estimate', 'time_logged' => $this->duration($entity, $field),
      'origin' => $this->text((string) $entity->get('origin')->value),
      'branch_name', 'base_branch' => $this->mono((string) $entity->get($field)->value),
      'stall_reason' => $this->stall($entity),
      'ticket_type' => $this->text(Unicode::ucfirst($this->labelsOf($entity, $field))),
      default => $this->text($this->labelsOf($entity, $field)),
    };
    return $this->row($label, $value);
  }

  /**
   * The read-only blocks of the rail and the fields each one shows.
   */
  public const array GROUPS = [
    'effort' => ['time_logged'],
    'code' => ['branch_name', 'base_branch', 'environments', 'env_vars'],
  ];

  /**
   * The editable blocks of the rail: three headless groups, then Relations.
   *
   * Each group is its own plain list, so the gap between two lists separates
   * them. Stall and creator are the page header's, the runs the Runs zone's;
   * sub-tickets are the main area's.
   */
  public const array PROPERTY_BLOCKS = [
    'properties' => [
      ['assignee_user_id', 'reviewers'],
      ['ticket_type', 'priority', 'labels', 'milestone_id'],
      ['conductor_id', 'recipe'],
      ['time_estimate', 'time_logged'],
    ],
    // Collapsed, below a rule.
    'relations' => [
      ['parent_id', 'blocked_by', 'origin'],
    ],
  ];

  /**
   * Tickets as one wrapping row of equal-width linked identifier chips.
   *
   * @param list<\Drupal\bb_core\Entity\BbTicketInterface> $tickets
   *   Tickets the reader may view; the caller filters.
   *
   * @return array<string, mixed>
   *   A plain `list` with the one row.
   */
  public function ticketChips(array $tickets): array {
    // Every chip is as wide as the longest identifier.
    $sizer = '';
    foreach ($tickets as $ticket) {
      $sizer = mb_strlen($ticket->getIdentifier()) > mb_strlen($sizer) ? $ticket->getIdentifier() : $sizer;
    }
    $chips = array_map(
      fn(BbTicketInterface $ticket): array => $this->badge($ticket->getIdentifier(), 'neutral', [
        'mono' => TRUE,
        'sizer' => $sizer,
        'url' => $ticket->toUrl()->toString(),
      ]),
      $tickets,
    );
    $row = $this->chipsRow('', $chips);
    unset($row['cells']['label']);
    return $this->list([$row]);
  }

  /**
   * Opens the collapsed Relations block when one of its fields is named.
   *
   * @param array<string, mixed> $blocks
   *   The blocks as propertiesBlock() returns them.
   * @param list<string> $fields
   *   Fields the form just answered for.
   *
   * @return array<string, mixed>
   *   The blocks.
   */
  public static function openRelationsFor(array $blocks, array $fields): array {
    if (isset($blocks['relations']) && array_intersect($fields, self::PROPERTY_BLOCKS['relations'][0])) {
      $blocks['relations']['#props']['open'] = TRUE;
    }
    return $blocks;
  }

  /**
   * The rail's editable block.
   *
   * @param array<string, array<string, mixed>> $rows
   *   The `list` items keyed by field, as build() returns them; editable
   *   fields may already carry picker cells.
   * @param string $heading
   *   The first block's heading.
   *
   * @return array<string, mixed>
   *   A `zone` keyed `properties` and a collapsed `collapsible` keyed
   *   `relations`, each when it has a row, holding one `list` per group.
   */
  public function propertiesBlock(array $rows, string $heading = 'Properties'): array {
    $blocks = [];
    foreach (self::PROPERTY_BLOCKS as $block => $groups) {
      $lists = [];
      foreach ($groups as $fields) {
        // In the group's own order, not in build()'s.
        $items = array_values(array_filter(array_map(static fn (string $field): ?array => $rows[$field] ?? NULL, $fields)));
        if ($items !== []) {
          $lists[] = $this->list($items);
        }
      }
      if ($lists === []) {
        continue;
      }
      $blocks[$block] = $block === 'relations' ? [
        '#type' => 'component',
        '#component' => 'bb_theme:collapsible',
        '#props' => ['open' => FALSE, 'tone' => 'inspector', 'summary' => $this->summary($groups, $rows)],
        '#slots' => ['label' => ['#plain_text' => 'Relations'], 'content' => $lists],
      ] : [
        '#type' => 'component',
        '#component' => 'bb_theme:zone',
        '#props' => ['inset' => 'none', 'gap' => 'md', 'columns' => 1],
        '#slots' => ['heading' => ['#plain_text' => $heading], 'content' => $lists],
      ];
    }
    return $blocks;
  }

  /**
   * A collapsed block's summary: how many of its rows are filled.
   *
   * @param array<int, array<int, string>> $groups
   *   The block's field groups.
   * @param array<string, array<string, mixed>> $rows
   *   The `list` items keyed by field.
   *
   * @return string
   *   E.g. "2 set", empty when nothing is.
   */
  private function summary(array $groups, array $rows): string {
    $filled = count(array_filter(
      array_intersect_key($rows, array_flip(array_merge(...$groups))),
      fn(array $row): bool => !$this->isEmpty($row),
    ));
    return $filled === 0 ? '' : (string) new TranslatableMarkup('@count set', ['@count' => $filled]);
  }

  /**
   * A collapsed group's summary: Code reads "branch · base".
   *
   * @param string $group
   *   A key of self::GROUPS.
   * @param array<string, array<string, mixed>> $rows
   *   The `list` items keyed by field.
   *
   * @return string
   *   The summary, empty when nothing is set.
   */
  public function groupSummary(string $group, array $rows): string {
    if ($group !== 'code') {
      return $this->summary([self::GROUPS[$group]], $rows);
    }
    $values = array_map(
      fn(string $field): string => isset($rows[$field]) && !$this->isEmpty($rows[$field]) ? (string) ($rows[$field]['cells']['value']['value'] ?? '') : '',
      ['branch_name', 'base_branch'],
    );
    return implode(' · ', array_filter($values));
  }

  /**
   * One read-only block of the rail, without its empty rows.
   *
   * Every block is open; collapsed by the reader, its header summarises how
   * many rows it holds. A block with no filled row renders nothing.
   *
   * @param string $group
   *   A key of self::GROUPS.
   * @param array<string, array<string, mixed>> $rows
   *   The `list` items keyed by field, as build() returns them.
   *
   * @return array<string, mixed>
   *   The `collapsible` render array, or an empty array.
   */
  public function groupBlock(string $group, array $rows): array {
    $list = $this->groupRows($group, $rows);
    if ($list === []) {
      return [];
    }
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:collapsible',
      '#props' => ['open' => TRUE, 'tone' => 'inspector', 'summary' => $this->groupSummary($group, $rows)],
      '#slots' => [
        'label' => $this->groupLabel($group),
        'content' => $list,
      ],
    ];
  }

  /**
   * A block's label, plain text like every other collapsible's: Billing's too.
   *
   * @param string $group
   *   A key of self::GROUPS.
   *
   * @return array<string, mixed>
   *   A plain-text render array.
   */
  public function groupLabel(string $group): array {
    return [
      '#plain_text' => match ($group) {
        'effort' => 'Effort',
        'code' => 'Code',
        default => 'Related',
      },
    ];
  }

  /**
   * A block's filled rows as one list, or an empty array.
   *
   * @param string $group
   *   A key of self::GROUPS.
   * @param array<string, array<string, mixed>> $rows
   *   The `list` items keyed by field, as build() returns them.
   *
   * @return array<string, mixed>
   *   The `list` render array, or an empty array.
   */
  public function groupRows(string $group, array $rows): array {
    $filled = array_filter(
      array_intersect_key($rows, array_flip(self::GROUPS[$group])),
      fn(array $row): bool => !$this->isEmpty($row),
    );
    return $filled === [] ? [] : $this->list($filled);
  }

  /**
   * The env-vars row: the keys, a withheld value, and where they came from.
   *
   * THE VALUE NEVER ENTERS THE RENDER ARRAY. Masking is structural rather than
   * cosmetic — the `masked` cell carries no `value` at all, so there is nothing
   * in the markup for a reader, a cache or a view-source to recover.
   *
   * THE PROVENANCE IS CARRIED BY THE WORDS, not by the colour: both quiet badge
   * tones render identically, and a state must never be conveyed by colour
   * alone.
   *
   * @return array<string, mixed>
   *   The `list` item.
   */
  private function envVars(BbTicketInterface $ticket): array {
    $effective = EnvVars::parse((string) $ticket->get('effective_env_vars')->value);
    if ($effective === []) {
      return $this->row('Env vars', $this->dash());
    }
    $own = EnvVars::parse((string) $ticket->get('env_vars')->value);
    $inherited = array_diff_key($effective, $own);

    return $this->row(
      'Env vars',
      // No `value` and no revealed content: the cell renders the withheld-value
      // token and there is nothing to reveal.
      ['kind' => 'masked', 'revealed' => FALSE],
      [
        'key' => ['kind' => 'mono', 'value' => implode(', ', array_keys($effective))],
        'origin' => [
          'kind' => 'badge',
          // `own` the moment the ticket sets any of them itself, because that
          // is the statement a reader acts on: an override here is what they
          // can change on this screen.
          'label' => count($inherited) === count($effective) ? 'inherited' : 'own',
          'tone' => 'neutral',
          // THE TWO EMPTY STRINGS ARE DATA, NOT PADDING, and they are the same
          // lie Storybook tells about the picker's `icon` told once more. The
          // cell macro forwards `icon: c.icon` and `suffix: c.suffix` to
          // `badge` UNCONDITIONALLY — unlike `tone`/`dot`/`mono`/`mine` it
          // gives neither a `|default()` — and both props are typed `string`,
          // so an absent key arrives at SDC as NULL and the render THROWS.
          // json-schema-faker invents values for them in Storybook, which is
          // why the scene declares neither and renders anyway.
          //
          // EMPTY RATHER THAN A SPRITE NAME because the scene is the design and
          // the scene's badge carries no icon and no suffix: the provenance is
          // carried by the WORDS (see above), and `badge.twig` skips both on a
          // falsy value, so this renders exactly the badge the scene shows.
          // Naming a real sprite here would put a mark on the screen that no
          // design asked for.
          'icon' => '',
          'suffix' => '',
        ],
      ],
    );
  }

  /**
   * {@inheritdoc}
   *
   * The ticket inspector says "None" where the v3 frames do (gap 19).
   */
  protected function dash(): array {
    return ['kind' => 'text', 'value' => (string) new TranslatableMarkup('None'), 'emphasis' => 'faint'];
  }

  /**
   * A time field in seconds as effort — `4 h`, `45 min`.
   *
   * Both fields are stored in SECONDS and are agent-proposed and
   * human-confirmed, so the rail reads them rather than deriving them from run
   * footprints.
   *
   * @return array<string, mixed>
   *   The value cell.
   */
  private function duration(BbTicketInterface $ticket, string $field): array {
    $seconds = $ticket->get($field)->value;
    if ($seconds === NULL || $seconds === '') {
      return $this->dash();
    }
    return $this->text($this->date->effort((int) $seconds));
  }

  /**
   * A ticket-relation row: each related ticket a linked chip, side by side.
   *
   * A ticket the reader may not open stays an unlinked chip, so the row never
   * offers a link that answers 403.
   *
   * @return array<string, mixed>
   *   The `list` item.
   */
  private function relationRow(string $label, BbTicketInterface $ticket, string $field): array {
    $chips = [];
    foreach ($ticket->get($field)->referencedEntities() as $entity) {
      $identifier = $entity instanceof BbTicketInterface
        ? $entity->getIdentifier()
        : (string) $entity->label();
      $chip = $this->badge($identifier, 'neutral', ['mono' => TRUE]);
      $chips[] = $chip + ($entity->access('view') ? ['url' => $entity->toUrl()->toString()] : []);
    }
    return $this->chipsRow($label, $chips);
  }

  /**
   * The Created by row: the creator, then the ticket's age.
   *
   * @return array<string, mixed>
   *   The `list` item, with the age's `#cache`.
   */
  private function createdByRow(string $label, BbTicketInterface $ticket): array {
    $owner = $this->labelsOf($ticket, 'owner_user_id');
    if ($owner === '') {
      return $this->row($label, $this->dash());
    }
    $age = $this->date->age((int) $ticket->get('created')->value);
    return $this->row($label, $this->text($owner . ' · ' . $age['#props']['label'])) + ['#cache' => $age['#cache']];
  }

  /**
   * The runs summary row, carrying the summary's own cacheability.
   *
   * A dash, which the Properties block leaves out, when the reader would be
   * told "No runs yet" about runs they cannot see.
   *
   * @return array<string, mixed>
   *   The `list` item, with the summary's `#cache`.
   */
  private function runsRow(string $label, BbTicketInterface $ticket): array {
    $summary = $this->runSummary->forTicket($ticket->id());
    if ($summary === NULL) {
      return $this->row($label, $this->dash()) + ['#cache' => RunSummary::CACHE];
    }
    return $this->row($label, ['kind' => 'badge'] + $summary->badge()) + ['#cache' => $summary->build()['#cache']];
  }

  /**
   * A stall badge, degrading to a faint dash when the ticket is moving.
   *
   * A frozen stall carries when the hold started as the badge suffix.
   *
   * @return array<string, mixed>
   *   The value cell.
   */
  private function stall(BbTicketInterface $ticket): array {
    $reason = (string) $ticket->get('stall_reason')->value;
    if ($reason === '') {
      return $this->dash();
    }
    return ['kind' => 'badge'] + TicketStallReason::badge(
      $reason,
      TicketStallReason::stamp($ticket),
    );
  }

}
