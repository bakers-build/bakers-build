<?php

declare(strict_types=1);

namespace Drupal\bb_core\Routing;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\entity\Routing\AdminHtmlRouteProvider;

/**
 * Describes the invitation's revoke confirm page.
 */
final class BbInviteRouteProvider extends AdminHtmlRouteProvider {

  /**
   * {@inheritdoc}
   */
  public function getRoutes(EntityTypeInterface $entity_type) {
    $collection = parent::getRoutes($entity_type);
    $collection->get('entity.bb_invite.delete_form')?->setDefault('_description', 'Confirm the deletion of this invitation.');
    return $collection;
  }

}
