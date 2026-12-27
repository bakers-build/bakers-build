<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\user\UserInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Personal weekday template for AI planning.
 */
final class WorkTimeSettings {

  use WorkTimePersistenceTrait;

  /**
   * Constructs the application service.
   */
  public function __construct(
    private EntityTypeManagerInterface $entities,
    private WorkTimeMutation $mutation,
    private WorkTimeRecords $records,
  ) {}

  /**
   * Returns the current owner's schedule, or NULL before the first save.
   */
  public function schedule(): ?array {
    $user = $this->entities->getStorage('user')->loadUnchanged($this->records->owner());
    assert($user instanceof UserInterface);
    $schedule = $user->get('work_schedule');
    // Storage loads a never saved schedule as one item without values.
    return $schedule->isEmpty() ? NULL : $schedule->getValue()[0];
  }

  /**
   * The current owner's scheduled seconds, or NULL before the first save.
   *
   * @return list<int>|null
   *   Monday to Sunday; zero is a day off.
   */
  public function weekdays(): ?array {
    $schedule = $this->schedule();
    return $schedule === NULL ? NULL : array_map(static fn (int $day): int => (int) $schedule['day_' . $day], range(0, 6));
  }

  /**
   * Replaces the current owner's single weekday schedule.
   */
  public function saveSchedule(array $days, ?int $cap): UserInterface {
    $owner = $this->records->owner();
    if (count($days) !== 7 || !array_is_list($days)) {
      throw new \InvalidArgumentException('Supply all seven weekday durations.');
    }
    foreach ($days as $seconds) {
      WorkTimeRules::seconds($seconds, 0);
    }
    if ($cap !== NULL) {
      WorkTimeRules::seconds($cap, 0);
    }
    return $this->mutation->run('owner:' . $owner, function () use ($owner, $days, $cap): UserInterface {
      $user = $this->entities->getStorage('user')->loadUnchanged($owner);
      assert($user instanceof UserInterface);
      $item = ['cap' => $cap];
      foreach ($days as $index => $seconds) {
        $item['day_' . $index] = $seconds;
      }
      $user->set('work_schedule', [$item]);
      $this->persist($user);
      return $user;
    });
  }

}
