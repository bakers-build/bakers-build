<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_track\Entity\Submission;
use Drupal\bb_track\Entity\Worklog;

/**
 * Discards, restores and closes an owner's AI proposals.
 */
final class Proposals {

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
   * What a reader saw: changes with any entry added, removed or edited.
   *
   * @param array<int, \Drupal\bb_track\Entity\Worklog> $entries
   *   The shown entries.
   */
  public static function digest(array $entries): string {
    $versions = array_map(static fn (Worklog $entry): string => $entry->version(), $entries);
    sort($versions);
    return hash('sha256', implode(' ', $versions));
  }

  /**
   * Live proposed entries of the owned submissions, in chronological order.
   *
   * @param list<int> $ids
   *   Submission ids.
   *
   * @return list<\Drupal\bb_track\Entity\Worklog>
   *   Entries.
   */
  public function proposed(array $ids): array {
    return $this->entries($ids, 'proposed');
  }

  /**
   * Removes every proposed entry of the submissions and closes them.
   *
   * @param list<int> $ids
   *   Submission ids.
   * @param string $seen
   *   Digest of the entries the reader confirmed.
   *
   * @return int
   *   Entries removed.
   */
  public function discard(array $ids, string $seen): int {
    return $this->mutation->run('owner:' . $this->records->owner(), function () use ($ids, $seen): int {
      foreach ($ids as $id) {
        $this->loadOwn($id);
      }
      $entries = $this->proposed($ids);
      if (self::digest($entries) !== $seen) {
        throw new \DomainException('This proposal has changed since you opened it. Nothing was discarded; check the week and try again.');
      }
      // Days discarded before leave the proposal, so no old Undo reopens it.
      foreach ($this->entries($ids, 'proposed', 1) as $entry) {
        $this->persist($entry->set('submission_id', NULL));
      }
      // Sourced rows become voided tombstones, so a retry cannot revive them.
      $this->entities->getStorage('bb_track_worklog')->delete($entries);
      array_walk($ids, $this->close(...));
      return count($entries);
    });
  }

  /**
   * Takes proposed entries out of the proposal so that Undo can restore them.
   *
   * @param list<\Drupal\bb_track\Entity\Worklog> $entries
   *   Proposed entries, read under the owner's lock.
   */
  public function void(array $entries): void {
    foreach ($entries as $entry) {
      $this->persist($entry->set('voided', TRUE));
    }
    foreach (self::submissionIds($entries) as $id) {
      $this->close($id);
    }
  }

  /**
   * Restores the entries of a discarded day, or nothing.
   *
   * @param array{ids: list<int>, kept: list<int>} $undo
   *   What WeekSheet::discardDay() returned.
   */
  public function restore(array $undo): void {
    $owner = $this->records->owner();
    $this->mutation->run('owner:' . $owner, function () use ($undo, $owner): void {
      $storage = $this->entities->getStorage('bb_track_worklog');
      $entries = [];
      foreach ($undo['ids'] as $id) {
        $entry = $storage->loadUnchanged($id);
        if (!$entry instanceof Worklog || (int) $entry->getOwnerId() !== $owner
          || !$entry->get('voided')->value || $entry->get('state')->value !== 'proposed'
          || $entry->get('submission_id')->isEmpty()) {
          throw new \DomainException('These entries can no longer be restored. Nothing was changed.');
        }
        $this->requireFreeCell($entry, $undo['kept']);
        $entries[] = $entry;
      }
      foreach (self::submissionIds($entries) as $id) {
        $this->reopen($this->loadOwn($id));
      }
      foreach ($entries as $entry) {
        $this->persist($entry->set('voided', FALSE));
      }
    });
  }

  /**
   * Closes a proposal without proposed entries; the one rule for every path.
   *
   * With recorded time it is a draft to submit, without it is discarded.
   *
   * @return string
   *   The resulting state.
   */
  public function close(int $id): string {
    $submission = $this->loadOwn($id);
    if ($submission->get('state')->value === 'proposed' && $this->proposed([$id]) === []) {
      $submission->serviceTransition = TRUE;
      $submission->set('state', $this->entries([$id], 'recorded') === [] ? 'discarded' : 'draft')->save();
    }
    return $submission->get('state')->value;
  }

  /**
   * Refuses to restore into a cell that holds time added since the discard.
   *
   * @param \Drupal\bb_track\Entity\Worklog $entry
   *   The entry to restore.
   * @param list<int> $kept
   *   Entries that were live beside it when it was discarded.
   */
  private function requireFreeCell(Worklog $entry, array $kept): void {
    $query = $this->entities->getStorage('bb_track_worklog')->getQuery()->accessCheck(FALSE)
      ->condition('owner_user_id', $entry->getOwnerId())
      ->condition('voided', 0)
      ->condition('work_date', $entry->get('work_date')->value)
      ->condition('project_id', $entry->get('project_id')->target_id);
    $ticket = $entry->get('ticket_id')->target_id;
    $ticket ? $query->condition('ticket_id', $ticket) : $query->notExists('ticket_id');
    if (array_diff(array_map('intval', $query->execute()), $kept) !== []) {
      throw new \DomainException('This day holds new time in the same place, so the discarded entries were not restored. Nothing was changed.');
    }
  }

  /**
   * Makes a closed proposal open again for its restored entries.
   */
  private function reopen(Submission $submission): void {
    $state = $submission->get('state')->value;
    if ($state === 'submitted') {
      throw new \DomainException('This week was submitted in the meantime. Nothing was changed.');
    }
    if ($state !== 'proposed') {
      $submission->serviceTransition = TRUE;
      $submission->set('state', 'proposed')->save();
    }
  }

  /**
   * Entries of the owned submissions in one state, live ones by default.
   *
   * @param list<int> $ids
   *   Submission ids.
   * @param string $state
   *   Entry state.
   * @param int $voided
   *   Pass 1 for the voided entries.
   *
   * @return list<\Drupal\bb_track\Entity\Worklog>
   *   Entries in chronological order.
   */
  private function entries(array $ids, string $state, int $voided = 0): array {
    if ($ids === []) {
      return [];
    }
    $storage = $this->entities->getStorage('bb_track_worklog');
    $found = $storage->getQuery()->accessCheck(FALSE)
      ->condition('submission_id', $ids, 'IN')
      ->condition('owner_user_id', $this->records->owner())
      ->condition('state', $state)
      ->condition('voided', $voided)->sort('work_date')->sort('id')->execute();
    $storage->resetCache($found);
    /** @var list<\Drupal\bb_track\Entity\Worklog> $entries */
    $entries = array_values($storage->loadMultiple($found));
    return $entries;
  }

  /**
   * The submissions the entries belong to.
   *
   * @param list<\Drupal\bb_track\Entity\Worklog> $entries
   *   Entries.
   *
   * @return list<int>
   *   Submission ids.
   */
  public static function submissionIds(array $entries): array {
    return array_values(array_unique(array_filter(array_map(
      static fn (Worklog $entry): int => (int) $entry->get('submission_id')->target_id,
      $entries,
    ))));
  }

  /**
   * Loads the stored submission and requires the current owner.
   */
  private function loadOwn(int $id): Submission {
    $submission = $this->entities->getStorage('bb_track_submission')->loadUnchanged($id);
    if (!$submission instanceof Submission || (int) $submission->getOwnerId() !== $this->records->owner()) {
      throw new \DomainException('Submission unavailable.');
    }
    return $submission;
  }

}
