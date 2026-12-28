<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Covers bakers_thread_create.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ThreadCreateToolTest extends ThreadToolTestBase {

  /**
   * The runner's owner creates a new thread about a ticket.
   */
  public function testOwnerCreatesThread(): void {
    $ticket = $this->ticket('TH-1');
    $out = $this->outputs($this->runTool('bakers_thread_create', [
      'conductor' => $this->runner->uuid(),
      'title' => 'Ask',
      'ticket' => $ticket->getIdentifier(),
    ]));
    self::assertSame('new', $out['state']);
    $read = $this->outputs($this->runTool('bakers_thread_read', ['thread' => $out['uuid']]));
    self::assertSame(['Ask', $ticket->getIdentifier(), 'actor'], [$read['title'], $read['ticket'], $read['owner']]);
  }

  /**
   * A worktree is asked for at creation and shows as the thread's branch.
   */
  public function testWorktreeIsAskedForAtCreation(): void {
    $branches = [];
    foreach ([[], ['worktree' => FALSE], ['worktree' => TRUE], ['worktree' => TRUE]] as $input) {
      $input += ['conductor' => $this->runner->uuid(), 'title' => 'Ask'];
      $out = $this->outputs($this->runTool('bakers_thread_create', $input));
      $branches[] = $this->outputs($this->runTool('bakers_thread_read', ['thread' => $out['uuid']]))['branch'];
    }
    self::assertSame([NULL, NULL], [$branches[0], $branches[1]]);
    self::assertMatchesRegularExpression('#^thread/[0-9a-f]{12}$#', $branches[2]);
    self::assertNotSame($branches[2], $branches[3]);
  }

  /**
   * Neither a lead nor an administrator opens an agent on someone's runner.
   */
  #[TestWith([FALSE])]
  #[TestWith([TRUE])]
  public function testLeadIsRefused(bool $administrator): void {
    $lead = $this->actAs('lead', TRUE);
    if ($administrator) {
      $this->makeAdministrator($lead);
    }
    self::assertFalse($this->runTool('bakers_thread_create', ['conductor' => $this->runner->uuid(), 'title' => 'Ask'])->isSuccess());
    $count = $this->container->get('entity_type.manager')->getStorage('bb_thread')->getQuery()->accessCheck(FALSE)->count()->execute();
    self::assertSame(0, (int) $count);
  }

}
