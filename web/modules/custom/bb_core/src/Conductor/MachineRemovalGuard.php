<?php

declare(strict_types=1);

namespace Drupal\bb_core\Conductor;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\bb_core\Run\ActiveRuns;

/**
 * Says whether a machine may be deleted by its owner.
 *
 * Applies to instance admins too, but only in the UI: storage does not call
 * it, so drush can still delete any machine.
 */
final class MachineRemovalGuard {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ActiveRuns $activeRuns,
  ) {
  }

  /**
   * The machine's conductors.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbConductorInterface>
   *   Conductors keyed by id.
   */
  public function conductors(BbMachineInterface $machine): array {
    $storage = $this->entityTypeManager->getStorage('bb_conductor');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('machine', $machine->id())
      ->sort('id')
      ->execute();
    /** @var array<int|string, \Drupal\bb_core\Entity\BbConductorInterface> */
    return $ids === [] ? [] : $storage->loadMultiple($ids);
  }

  /**
   * Conductors that are online or have an active run.
   *
   * @return array<int|string, \Drupal\bb_core\Entity\BbConductorInterface>
   *   Blocking conductors keyed by id.
   */
  public function blockers(BbMachineInterface $machine): array {
    $conductors = $this->conductors($machine);
    if ($conductors === []) {
      return [];
    }
    $query = $this->entityTypeManager->getStorage('bb_run')->getAggregateQuery()->accessCheck(FALSE)
      ->condition('conductor_id', array_keys($conductors), 'IN')
      ->groupBy('conductor_id');
    $busy = array_column($this->activeRuns->narrow($query)->execute(), 'conductor_id', 'conductor_id');
    return array_filter(
      $conductors,
      static fn ($conductor): bool => $conductor->getStatus() === 'online' || isset($busy[$conductor->id()]),
    );
  }

  /**
   * Turns the machine and each of its runners off, for a deleted account.
   */
  public function disable(BbMachineInterface $machine): void {
    // The machine first, so no ticket moves to another of its runners.
    $machine->setUnpublished()->save();
    foreach ($this->conductors($machine) as $conductor) {
      if ($conductor->get('active')->value) {
        $conductor->set('active', FALSE)->save();
      }
    }
  }

  /**
   * The warning that names the conductors keeping a machine in use.
   *
   * @param \Drupal\bb_core\Entity\BbMachineInterface $machine
   *   The machine.
   * @param array<int|string, \Drupal\bb_core\Entity\BbConductorInterface> $blockers
   *   Its blocking conductors.
   *
   * @return array<string, mixed>
   *   A `message` component.
   */
  public function blockedMessage(BbMachineInterface $machine, array $blockers): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:message',
      '#props' => ['status' => 'warning'],
      '#slots' => [
        'body' => [
          'sentence' => ['#markup' => new TranslatableMarkup('%label is in use: these runners are online or have an active run. Stop them first.', ['%label' => $machine->label()])],
          'runners' => [
            '#theme' => 'item_list',
            '#items' => array_values(array_map(static fn ($conductor): string => (string) $conductor->label(), $blockers)),
          ],
        ],
      ],
    ];
  }

  /**
   * Whether any run or ticket references one of the machine's conductors.
   */
  public function hasHistory(BbMachineInterface $machine): bool {
    $ids = array_keys($this->conductors($machine));
    if ($ids === []) {
      return FALSE;
    }
    foreach (['bb_run', 'bb_ticket'] as $type) {
      $count = $this->entityTypeManager->getStorage($type)->getQuery()->accessCheck(FALSE)
        ->condition('conductor_id', $ids, 'IN')
        ->count()
        ->execute();
      if ($count > 0) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
