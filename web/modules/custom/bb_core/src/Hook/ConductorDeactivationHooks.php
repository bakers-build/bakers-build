<?php

declare(strict_types=1);

namespace Drupal\bb_core\Hook;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\bb_core\Conductor\ConductorDeactivationReassigner;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachineInterface;

/**
 * Reassigns tickets and drops preview tokens when a conductor gets no work.
 *
 * Either the conductor or its machine was disabled.
 */
final class ConductorDeactivationHooks {

  public function __construct(
    private readonly ConductorDeactivationReassigner $reassigner,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly CacheTagsInvalidatorInterface $cacheTags,
  ) {
  }

  /**
   * Implements hook_bb_conductor_presave().
   */
  #[Hook('bb_conductor_presave')]
  public function conductorPresave(EntityInterface $entity): void {
    if ($entity instanceof BbConductorInterface && !$entity->isActive()) {
      $entity->set('preview_token', NULL);
    }
  }

  /**
   * Implements hook_bb_conductor_update().
   */
  #[Hook('bb_conductor_update')]
  public function conductorUpdate(EntityInterface $entity): void {
    if (!$entity instanceof BbConductorInterface) {
      return;
    }
    $original = $entity->getOriginal();
    if (!$original instanceof BbConductorInterface
      || $entity->isPublished()
      || !$original->isPublished()) {
      return;
    }
    $this->reassigner->reassign($entity);
  }

  /**
   * Implements hook_bb_machine_update().
   *
   * The runners keep their own switch, so enabling the machine returns each to
   * its own state. Those already disabled handed their tickets over before.
   */
  #[Hook('bb_machine_update')]
  public function machineUpdate(BbMachineInterface $machine): void {
    $original = $machine->getOriginal();
    if (!$original instanceof BbMachineInterface || $machine->isPublished() === $original->isPublished()) {
      return;
    }
    $conductors = $this->entityTypeManager->getStorage('bb_conductor')
      ->loadByProperties(['machine' => $machine->id(), 'active' => TRUE]);
    // Their own rows do not change, but whether they get work does.
    $this->cacheTags->invalidateTags(array_merge(['bb_conductor_list'], ...array_map(
      static fn (EntityInterface $conductor): array => $conductor->getCacheTags(),
      array_values($conductors),
    )));
    if ($machine->isPublished()) {
      return;
    }
    foreach ($conductors as $conductor) {
      if (!$conductor instanceof BbConductorInterface) {
        continue;
      }
      if (!$conductor->get('preview_token')->isEmpty()) {
        $conductor->set('preview_token', NULL)->save();
      }
      $this->reassigner->reassign($conductor);
    }
  }

}
