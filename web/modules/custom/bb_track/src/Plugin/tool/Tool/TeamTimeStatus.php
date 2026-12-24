<?php

declare(strict_types=1);

namespace Drupal\bb_track\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbTeamInterface;
use Drupal\bb_track\WorkTimeRules;
use Drupal\bb_track\WorklogScope;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Reads per-member, per-day time totals of a team the caller leads.
 */
#[Tool(
  id: 'bakers_team_time_status',
  label: new TranslatableMarkup('Team time status'),
  description: new TranslatableMarkup("For a team lead: each active member's scheduled, recorded and proposed seconds per civil date (at most 31 dates), open proposed submissions and the last recorded date, counted on the team workspace's projects only. The schedule is the member's current weekday schedule for every date. Totals only, no entries."),
  operation: ToolOperation::Read,
  input_definitions: [
    'team' => new InputDefinition('string', new TranslatableMarkup('Team'), new TranslatableMarkup('UUID of a team the caller leads.')),
    'from' => new InputDefinition('string', new TranslatableMarkup('From'), new TranslatableMarkup('First civil date, Y-m-d.')),
    'to' => new InputDefinition('string', new TranslatableMarkup('To'), new TranslatableMarkup('Last civil date, Y-m-d, inclusive.')),
  ],
  output_definitions: [
    'members' => new ListOutputDefinition(
      label: new TranslatableMarkup('Members'),
      description: new TranslatableMarkup('Active members, sorted by username.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Member'),
        description: new TranslatableMarkup('One member and their totals.'),
        property_definitions: [
          'uuid' => new OutputDefinition('string', new TranslatableMarkup('UUID'), new TranslatableMarkup('User UUID.')),
          'name' => new OutputDefinition('string', new TranslatableMarkup('Name'), new TranslatableMarkup('The username.')),
          'display_name' => new OutputDefinition('string', new TranslatableMarkup('Display name'), new TranslatableMarkup('The name the web UI shows; for a service account the name typed at creation.')),
          'full_name' => new OutputDefinition('string', new TranslatableMarkup('Full name'), new TranslatableMarkup('The full name, or null without one.'), nullable: TRUE),
          'open_submissions' => new OutputDefinition('integer', new TranslatableMarkup('Open submissions'), new TranslatableMarkup('Proposed submissions awaiting review, any date.')),
          'last_recorded_date' => new OutputDefinition('string', new TranslatableMarkup('Last recorded date'), new TranslatableMarkup('Latest recorded or approved date up to `to`, or null.'), nullable: TRUE),
          'days' => new ListOutputDefinition(
            label: new TranslatableMarkup('Days'),
            description: new TranslatableMarkup('Every date from `from` to `to`.'),
            item_definition: new MapOutputDefinition(
              label: new TranslatableMarkup('Day'),
              description: new TranslatableMarkup('Totals of one date.'),
              property_definitions: [
                'work_date' => new OutputDefinition('string', new TranslatableMarkup('Work date'), new TranslatableMarkup('Civil date, Y-m-d.')),
                'schedule_seconds' => new OutputDefinition('integer', new TranslatableMarkup('Schedule'), new TranslatableMarkup('Scheduled seconds for that weekday, or null without a schedule.'), nullable: TRUE),
                'recorded_seconds' => new OutputDefinition('integer', new TranslatableMarkup('Recorded'), new TranslatableMarkup('Recorded and approved seconds.')),
                'proposed_seconds' => new OutputDefinition('integer', new TranslatableMarkup('Proposed'), new TranslatableMarkup('Proposed, not yet booked seconds.')),
              ],
            ),
          ),
        ],
      ),
    ),
  ],
)]
final class TeamTimeStatus extends ToolBase {

  /**
   * Loads teams and users and runs the totals queries.
   */
  protected EntityTypeManagerInterface $entities;

  /**
   * The single policy source for reading other people's time.
   */
  protected WorklogScope $scope;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    // ToolBase's constructor is final, so the services are set here.
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entities = $container->get('entity_type.manager');
    $instance->scope = $container->get('bb_track.worklog_scope');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $dates = $this->dates($values);
    $scope = $this->ledScope($values['team'] ?? NULL);
    $totals = $this->totals($scope['owners'], $scope['projects'], $dates);
    $members = [];
    foreach ($this->entities->getStorage('user')->loadMultiple($scope['owners']) as $user) {
      if (!$user instanceof UserInterface || !$user->isActive()) {
        continue;
      }
      $uid = (int) $user->id();
      $schedule = $user->get('work_schedule')->isEmpty() ? NULL : $user->get('work_schedule')->first()?->getValue();
      $days = [];
      foreach ($dates as $date) {
        $seconds = $schedule['day_' . ((int) (new \DateTimeImmutable($date))->format('N') - 1)] ?? NULL;
        $days[] = [
          'work_date' => $date,
          'schedule_seconds' => $seconds === NULL ? NULL : (int) $seconds,
          'recorded_seconds' => $totals['recorded'][$uid][$date] ?? 0,
          'proposed_seconds' => $totals['proposed'][$uid][$date] ?? 0,
        ];
      }
      $full_name = $user->hasField('field_full_name') ? $user->get('field_full_name')->value : NULL;
      $members[$user->getAccountName()] = [
        'uuid' => (string) $user->uuid(),
        'name' => $user->getAccountName(),
        'display_name' => (string) $user->getDisplayName(),
        'full_name' => $full_name === NULL || $full_name === '' ? NULL : (string) $full_name,
        'open_submissions' => $totals['open'][$uid] ?? 0,
        'last_recorded_date' => $totals['last'][$uid] ?? NULL,
        'days' => $days,
      ];
    }
    ksort($members);
    return ExecutableResult::success(new TranslatableMarkup('@count members.', ['@count' => count($members)]), [
      'members' => array_values($members),
    ]);
  }

  /**
   * Every civil date of the validated range.
   *
   * @param array<string, mixed> $values
   *   The tool inputs.
   *
   * @return list<string>
   *   Dates, Y-m-d, in order.
   *
   * @throws \InvalidArgumentException
   */
  private function dates(array $values): array {
    $from = new \DateTimeImmutable(WorkTimeRules::date($values['from'] ?? NULL));
    $to = new \DateTimeImmutable(WorkTimeRules::date($values['to'] ?? NULL));
    if ($to < $from || $from->diff($to)->days > 30) {
      throw new \InvalidArgumentException('Select at most 31 civil dates, in order.');
    }
    $dates = [];
    for ($date = $from; $date <= $to; $date = $date->modify('+1 day')) {
      $dates[] = $date->format('Y-m-d');
    }
    return $dates;
  }

  /**
   * The caller's scope of the named team; one refusal for every other case.
   *
   * @return array{team: int, owners: list<int>, projects: list<int>}
   *   The led team's scope.
   *
   * @throws \InvalidArgumentException
   */
  private function ledScope(mixed $uuid): array {
    // Trusted lookup: WorklogScope decides access right below.
    $teams = is_string($uuid) && $uuid !== '' ? $this->entities->getStorage('bb_team')->loadByProperties(['uuid' => $uuid]) : [];
    $team = reset($teams);
    $scope = $team instanceof BbTeamInterface ? $this->scope->ledTeamScope($this->currentUser, $team) : NULL;
    if ($scope === NULL) {
      throw new \InvalidArgumentException(sprintf('Team %s does not exist or you do not lead it.', is_scalar($uuid) ? $uuid : ''));
    }
    return $scope;
  }

  /**
   * Totals of the scope's owners on the scope's projects.
   *
   * @param list<int> $owners
   *   Member uids.
   * @param list<int> $projects
   *   Team workspace project ids.
   * @param list<string> $dates
   *   The range, in order.
   *
   * @return array{recorded: array<int, array<string, int>>, proposed: array<int, array<string, int>>, last: array<int, string>, open: array<int, int>}
   *   Seconds per uid and date, last recorded date, open submissions per uid.
   */
  private function totals(array $owners, array $projects, array $dates): array {
    $totals = ['recorded' => [], 'proposed' => [], 'last' => [], 'open' => []];
    if ($owners === [] || $projects === []) {
      return $totals;
    }
    $storage = $this->entities->getStorage('bb_track_worklog');
    // Trusted aggregate reads, bounded by the led team's owners and projects
    // from WorklogScope; no entry leaves this method.
    $query = fn() => $storage->getAggregateQuery()->accessCheck(FALSE)
      ->condition('owner_user_id', $owners, 'IN')
      ->condition('project_id', $projects, 'IN')
      ->condition('voided', 0);
    $rows = $query()
      ->condition('work_date', $dates[0], '>=')
      ->condition('work_date', end($dates), '<=')
      ->groupBy('owner_user_id')->groupBy('work_date')->groupBy('state')
      ->aggregate('duration_seconds', 'SUM')
      ->execute();
    foreach ($rows as $row) {
      $kind = $row['state'] === 'proposed' ? 'proposed' : 'recorded';
      $uid = (int) $row['owner_user_id'];
      $totals[$kind][$uid][$row['work_date']] = ($totals[$kind][$uid][$row['work_date']] ?? 0) + (int) $row['duration_seconds_sum'];
    }
    $rows = $query()
      ->condition('state', 'proposed', '<>')
      ->condition('work_date', end($dates), '<=')
      ->groupBy('owner_user_id')
      ->aggregate('work_date', 'MAX')
      ->execute();
    foreach ($rows as $row) {
      $totals['last'][(int) $row['owner_user_id']] = (string) $row['work_date_max'];
    }
    $rows = $query()
      ->condition('submission_id.entity.state', 'proposed')
      ->groupBy('owner_user_id')->groupBy('submission_id')
      ->execute();
    foreach ($rows as $row) {
      $uid = (int) $row['owner_user_id'];
      $totals['open'][$uid] = ($totals['open'][$uid] ?? 0) + 1;
    }
    return $totals;
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    $access = AccessResult::allowedIf($account->isAuthenticated())->cachePerUser();
    return $return_as_object ? $access : $access->isAllowed();
  }

}
