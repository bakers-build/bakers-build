<?php

declare(strict_types=1);

namespace Drupal\bb_core\EventSubscriber;

use Drupal\jsonapi\ResourceType\ResourceTypeBuildEvent;
use Drupal\jsonapi\ResourceType\ResourceTypeBuildEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Leaves out of each run resource what belongs to the other kind of run.
 *
 * The resource type already names the kind, so `type` is hidden too.
 */
final class RunResourceTypeSubscriber implements EventSubscriberInterface {

  /**
   * The hidden fields by resource type.
   */
  private const array HIDDEN = [
    'bb_run--ticket' => ['type', 'thread_id'],
    'bb_run--thread' => ['type', 'ticket_id'],
  ];

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [ResourceTypeBuildEvents::BUILD => 'hideFields'];
  }

  /**
   * Hides the fields of the other kind.
   */
  public function hideFields(ResourceTypeBuildEvent $event): void {
    foreach ($event->getFields() as $field) {
      if (in_array($field->getInternalName(), self::HIDDEN[$event->getResourceTypeName()] ?? [], TRUE)) {
        $event->disableField($field);
      }
    }
  }

}
