<?php

declare(strict_types=1);

namespace Drupal\bb_core\ListBuilder;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\bb_core\Field\AvailabilityItemList;

/**
 * Provides the admin listing table for bakers.build machine entities.
 */
final class BbMachineListBuilder extends EntityListBuilder {

  /**
   * {@inheritdoc}
   */
  public function buildHeader(): array {
    return [
      'name' => $this->t('Name'),
      'availability' => $this->t('Availability'),
      'tickets' => $this->t('Tickets'),
    ] + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity): array {
    assert($entity instanceof BbMachineInterface);
    return [
      'name' => $entity->label(),
      'availability' => AvailabilityItemList::labelOf($entity),
      'tickets' => $entity->getTicketsTaken() . ' / ' . $entity->getMaxParallel(),
    ] + parent::buildRow($entity);
  }

}
