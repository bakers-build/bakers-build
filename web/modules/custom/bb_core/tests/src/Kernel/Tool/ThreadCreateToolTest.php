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
   * The context is read back as given; one that is too long creates nothing.
   */
  public function testOwnerGivesContext(): void {
    $input = ['conductor' => $this->runner->uuid(), 'title' => 'Ask'];
    $this->assertFailure($this->runTool('bakers_thread_create', $input + ['context' => str_repeat('x', 8001)]), 'at most 8000 characters');
    self::assertSame([], $this->container->get('entity_type.manager')->getStorage('bb_thread')->loadMultiple());

    $out = $this->outputs($this->runTool('bakers_thread_create', $input + ['context' => "Settled: a\nOpen: b"]));
    self::assertSame("Settled: a\nOpen: b", $this->outputs($this->runTool('bakers_thread_read', ['thread' => $out['uuid']]))['context']);
  }

  /**
   * A closed ticket can be talked about too.
   */
  public function testClosedTicketTakesThread(): void {
    $ticket = $this->ticket('TH-1', ['state' => 'done']);
    $out = $this->outputs($this->runTool('bakers_thread_create', [
      'conductor' => $this->runner->uuid(),
      'title' => 'Ask',
      'ticket' => $ticket->getIdentifier(),
    ]));
    self::assertSame($ticket->getIdentifier(), $this->outputs($this->runTool('bakers_thread_read', ['thread' => $out['uuid']]))['ticket']);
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
   * Labels are found or created by name in the project's workspace.
   */
  public function testOwnerSetsLabels(): void {
    $this->term('label', 'agent:sonnet');
    $out = $this->outputs($this->runTool('bakers_thread_create', [
      'conductor' => $this->runner->uuid(),
      'title' => 'Ask',
      'labels' => ['agent:sonnet', 'runtime:docker', 'agent:sonnet'],
    ]));
    self::assertSame(['agent:sonnet', 'runtime:docker'], $this->outputs($this->runTool('bakers_thread_read', ['thread' => $out['uuid']]))['labels']);
    self::assertCount(2, $this->container->get('entity_type.manager')->getStorage('bb_term')->loadMultiple());
  }

  /**
   * A label that cannot be created leaves no thread.
   */
  public function testRefusedLabelCreatesNothing(): void {
    self::assertFalse($this->runTool('bakers_thread_create', [
      'conductor' => $this->runner->uuid(),
      'title' => 'Ask',
      'labels' => ['agent:' . str_repeat('x', 300)],
    ])->isSuccess());
    self::assertSame([], $this->container->get('entity_type.manager')->getStorage('bb_thread')->loadMultiple());
  }

  /**
   * A label that now has another name is refused, not quietly replaced.
   */
  #[TestWith(['agent:sonnet', 'agent:opus', 'agent:sonnet'])]
  #[TestWith(['agent:gpt-5.1', 'agent:gpt-5.1', 'agent:gpt-5-1'])]
  public function testLabelOfAnotherNameIsRefused(string $created, string $name, string $asked): void {
    $this->term('label', $created)->set('name', $name)->save();
    $this->assertFailure($this->runTool('bakers_thread_create', [
      'conductor' => $this->runner->uuid(),
      'title' => 'Ask',
      'labels' => [$asked],
    ]), sprintf('The label %s is named %s here.', $asked, $name));
    self::assertSame([], $this->container->get('entity_type.manager')->getStorage('bb_thread')->loadMultiple());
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
    $this->term('label', 'agent:sonnet');
    self::assertFalse($this->runTool('bakers_thread_create', [
      'conductor' => $this->runner->uuid(),
      'title' => 'Ask',
      'labels' => ['agent:sonnet'],
    ])->isSuccess());
    $count = $this->container->get('entity_type.manager')->getStorage('bb_thread')->getQuery()->accessCheck(FALSE)->count()->execute();
    self::assertSame(0, (int) $count);
  }

}
