<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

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
   * A lead of the workspace may not open an agent on someone's runner.
   */
  public function testLeadIsRefused(): void {
    $this->actAs('lead', TRUE);
    self::assertFalse($this->runTool('bakers_thread_create', ['conductor' => $this->runner->uuid(), 'title' => 'Ask'])->isSuccess());
    $count = $this->container->get('entity_type.manager')->getStorage('bb_thread')->getQuery()->accessCheck(FALSE)->count()->execute();
    self::assertSame(0, (int) $count);
  }

}
