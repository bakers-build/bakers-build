<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\Tests\bb_core\Kernel\Tool\BakersToolTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The import audit fields and the creation time are written by the server only.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TicketImportFieldsTest extends BakersToolTestBase {

  /**
   * Nobody may edit them, neither on a new nor on an existing ticket.
   */
  public function testImportFieldsAreServerDerived(): void {
    $lead = $this->account('lead', ['skill_user']);
    $this->addMembership($this->workspace, $lead, ['lead']);
    $existing = $this->ticket('IF-1');
    $new = $this->container->get('entity_type.manager')->getStorage('bb_ticket')->create([
      'workflow' => 'bb_work',
      'title' => 'New',
      'project_id' => $this->project->id(),
    ]);
    self::assertInstanceOf(BbTicketInterface::class, $new);
    foreach (['created', 'imported_by', 'imported_at', 'imported_author'] as $field) {
      foreach ([$new, $existing] as $ticket) {
        self::assertFalse($ticket->get($field)->access('edit', $lead), $field);
      }
    }
  }

}
