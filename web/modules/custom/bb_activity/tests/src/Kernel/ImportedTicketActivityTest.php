<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_activity\Kernel;

use Drupal\bb_core\Entity\BbTicketInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * An imported ticket's insert is history, not news; later edits are news.
 */
#[Group('bb_activity')]
#[RunTestsInSeparateProcesses]
final class ImportedTicketActivityTest extends ActivityMailKernelTestBase {

  /**
   * Inserting it writes no activity and sends no mail; an update does.
   */
  public function testImportedInsertWritesNoActivity(): void {
    $assignee = $this->recipient('a', 'assignee-a');
    $reviewer = $this->recipient('a', 'reviewer-a');
    $this->tick($assignee, ['assigned']);
    $this->tick($reviewer, ['review']);
    $etm = $this->container->get('entity_type.manager');
    $ticket = $etm->getStorage('bb_ticket')->create([
      'workflow' => 'bb_work',
      'title' => 'Imported',
      'project_id' => $this->fixture('a', 'bb_project')->id(),
      'assignee_user_id' => $assignee->id(),
      'reviewers' => [$reviewer->id()],
      'imported_at' => 1700000000,
    ]);
    self::assertInstanceOf(BbTicketInterface::class, $ticket);
    $ticket->save();
    $activities = fn (): int => (int) $etm->getStorage('bb_activity')->getQuery()->accessCheck(FALSE)
      ->condition('ticket_id', $ticket->id())->count()->execute();

    self::assertSame(0, $activities());
    self::assertSame([], $this->mailsTo($assignee));
    self::assertSame([], $this->mailsTo($reviewer));

    $ticket->set('assignee_user_id', NULL)->save();
    $ticket->set('assignee_user_id', $assignee->id())->save();
    self::assertGreaterThan(0, $activities());
    self::assertCount(1, $this->mailsTo($assignee));
  }

}
