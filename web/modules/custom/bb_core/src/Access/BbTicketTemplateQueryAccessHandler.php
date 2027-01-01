<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\entity\QueryAccess\QueryAccessHandler;

/**
 * Lists ticket templates by permission, disabled ones included.
 */
final class BbTicketTemplateQueryAccessHandler extends QueryAccessHandler {

  use UnpublishedStaysVisibleTrait;

}
