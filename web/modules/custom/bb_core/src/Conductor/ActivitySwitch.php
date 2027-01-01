<?php

declare(strict_types=1);

namespace Drupal\bb_core\Conductor;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachineInterface;

/**
 * Enables and disables a runner or a machine for an account.
 *
 * The one way in for the web UI and the tools. What follows from disabling
 * sits in ConductorDeactivationHooks, so every other write has it too.
 */
final class ActivitySwitch {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * Sets the switch of a freshly loaded entry; the same value writes nothing.
   *
   * @throws \InvalidArgumentException
   *   When the account may not, or the entry does not validate.
   */
  public function set(BbConductorInterface|BbMachineInterface $entry, bool $active, AccountInterface $as): void {
    $kind = $entry instanceof BbMachineInterface ? 'machine' : 'conductor';
    $stored = $this->entityTypeManager->getStorage($entry->getEntityTypeId())->loadUnchanged($entry->id());
    if (!$stored instanceof $entry || !$stored->access('disable', $as)) {
      throw new \InvalidArgumentException(sprintf('You may not enable or disable %s %s: only the owner, or an admin of the workspace of the service account that owns it, may do this.', $kind, $entry->uuid()));
    }
    if ($stored->isPublished() === $active) {
      return;
    }
    $stored->set('active', $active);
    // As ContentEntityForm does: only the written field and the entity itself
    // are judged, not stored references the account cannot select.
    $violations = $stored->validate();
    $violations->filterByFields(array_diff(array_keys($stored->getFieldDefinitions()), ['active']));
    if (count($violations) > 0) {
      throw new \InvalidArgumentException(sprintf('The %s %s could not be saved: %s', $kind, $entry->uuid(), strip_tags((string) $violations->get(0)->getMessage())));
    }
    $stored->save();
  }

}
