<?php

declare(strict_types=1);

namespace Drupal\bb_core\Field;

use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;
use Drupal\bb_core\Entity\BbProjectInterface;

/**
 * Computes `private` for a project without a team, nothing otherwise.
 */
final class VisibilityItemList extends FieldItemList {

  use ComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  protected function computeValue(): void {
    $project = $this->getEntity();
    if ($project instanceof BbProjectInterface && $project->isPrivate()) {
      $this->list[0] = $this->createItem(0, 'private');
    }
  }

}
