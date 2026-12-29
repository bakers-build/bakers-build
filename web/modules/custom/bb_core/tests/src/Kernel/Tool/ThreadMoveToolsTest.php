<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\bb_core\Entity\BbThread;
use Drupal\bb_core\Entity\ThreadRun;
use Drupal\state_machine\Event\WorkflowTransitionEvent;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Covers bakers_thread_start, bakers_thread_end and bakers_thread_resume.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ThreadMoveToolsTest extends ThreadToolTestBase {

  /**
   * The runner's owner starts and ends a thread.
   */
  public function testOwnerMovesThread(): void {
    $input = ['thread' => $this->thread('Ask')->uuid()];
    foreach (['start' => 'waiting', 'end' => 'ended'] as $move => $state) {
      self::assertSame($input['thread'], $this->outputs($this->runTool('bakers_thread_' . $move, $input))['uuid']);
      self::assertSame($state, $this->outputs($this->runTool('bakers_thread_read', $input))['state']);
    }
    $this->assertFailure($this->runTool('bakers_thread_start', $input), 'The thread is ended and cannot take the move');
  }

  /**
   * The runner's owner resumes an ended thread once its run is closed.
   */
  public function testOwnerResumesThread(): void {
    $thread = $this->thread('Ask', 'ended');
    $input = ['thread' => $thread->uuid()];
    $this->assertFailure($this->runTool('bakers_thread_resume', $input), 'never ran');
    $run = $this->endedRun($thread);
    $this->assertFailure($this->runTool('bakers_thread_resume', $input), 'did not close');
    self::assertSame('ended', $this->outputs($this->runTool('bakers_thread_read', $input))['state']);

    $run->markClosed(1)->save();
    self::assertSame(['uuid' => $thread->uuid(), 'state' => 'waiting'], $this->outputs($this->runTool('bakers_thread_resume', $input)));
    self::assertSame('waiting', $this->outputs($this->runTool('bakers_thread_read', $input))['state']);
    $this->assertFailure($this->runTool('bakers_thread_resume', $input), 'The thread is waiting and cannot take the move');
  }

  /**
   * Labels given at the start are added; after it they are fixed.
   */
  public function testLabelsAreFixedOnceStarted(): void {
    foreach (['agent:sonnet', 'agent:opus', 'runtime:docker'] as $name) {
      $this->term('label', $name);
    }
    $created = $this->outputs($this->runTool('bakers_thread_create', [
      'conductor' => $this->runner->uuid(),
      'title' => 'Ask',
      'labels' => ['agent:sonnet'],
    ]));
    $input = ['thread' => $created['uuid']];
    $labels = fn (): array => $this->outputs($this->runTool('bakers_thread_read', $input))['labels'];

    $this->outputs($this->runTool('bakers_thread_start', $input + ['labels' => ['runtime:docker', 'agent:sonnet']]));
    self::assertSame(['agent:sonnet', 'runtime:docker'], $labels());

    $this->assertFailure($this->runTool('bakers_thread_start', $input + ['labels' => ['agent:opus']]), 'The thread is waiting and cannot take the move');
    self::assertSame(['agent:sonnet', 'runtime:docker'], $labels());
  }

  /**
   * A waiting thread whose label is deleted ends, instead of running without.
   */
  public function testDeletedLabelEndsWaitingThread(): void {
    $label = $this->term('label', 'agent:sonnet');
    $threads = [];
    foreach (['new', 'waiting', 'running'] as $state) {
      $threads[$state] = $this->thread($state, $state);
      $threads[$state]->set('labels', [$label->id()])->save();
    }
    $label->delete();
    foreach (['new' => 'new', 'waiting' => 'ended', 'running' => 'running'] as $before => $after) {
      $out = $this->outputs($this->runTool('bakers_thread_read', ['thread' => $threads[$before]->uuid()]));
      self::assertSame([$after, []], [$out['state'], $out['labels']], $before);
    }
  }

  /**
   * A waiting thread whose label is renamed ends, instead of following it.
   */
  public function testRenamedLabelEndsWaitingThread(): void {
    $label = $this->term('label', 'runtime:box');
    $threads = [];
    foreach (['new', 'waiting', 'running'] as $state) {
      $threads[$state] = $this->thread($state, $state);
      $threads[$state]->set('labels', [$label->id()])->save();
    }
    $unlabelled = $this->thread('Plain', 'waiting');
    $state = fn (BbThread $thread): string => $this->outputs($this->runTool('bakers_thread_read', ['thread' => $thread->uuid()]))['state'];

    $label->set('description', 'A sandbox')->save();
    self::assertSame('waiting', $state($threads['waiting']), 'Only a new name counts.');

    $label->set('name', 'idea')->save();
    self::assertSame(['new' => 'new', 'waiting' => 'ended', 'running' => 'running'], array_map($state, $threads));
    self::assertSame('waiting', $state($unlabelled));
  }

  /**
   * A label renamed while the thread starts or resumes ends it too.
   */
  #[TestWith(['start', 'new'])]
  #[TestWith(['resume', 'ended'])]
  public function testLabelRenamedDuringStartEndsThread(string $move, string $state): void {
    $label = $this->term('label', 'agent:sonnet');
    $thread = $this->thread('Ask', $state);
    $this->endedRun($thread)->markClosed(1)->save();
    $thread->set('labels', [$label->id()])->save();
    // Dispatched when the labels are checked and the thread is not saved yet.
    $this->container->get('event_dispatcher')->addListener('state_machine.pre_transition', static function (WorkflowTransitionEvent $event) use ($label, $move): void {
      if ($event->getTransition()->getId() === $move) {
        $label->set('name', 'agent:opus')->save();
      }
    });

    $input = ['thread' => $thread->uuid()];
    self::assertSame('ended', $this->outputs($this->runTool('bakers_thread_' . $move, $input))['state']);
    self::assertSame('ended', $this->outputs($this->runTool('bakers_thread_read', $input))['state']);
  }

  /**
   * A lead reads the thread but moves it nowhere, also as an administrator.
   */
  #[TestWith([FALSE])]
  #[TestWith([TRUE])]
  public function testLeadIsRefused(bool $administrator): void {
    $threads = [
      'start' => $this->thread('A'),
      'end' => $this->thread('B', 'waiting'),
      'resume' => $this->thread('C', 'ended'),
    ];
    $this->endedRun($threads['resume'])->markClosed(1)->save();
    $lead = $this->actAs('lead', TRUE);
    if ($administrator) {
      $this->makeAdministrator($lead);
    }
    foreach ($threads as $move => $thread) {
      $this->assertFailure($this->runTool('bakers_thread_' . $move, ['thread' => $thread->uuid()]), 'owner may do this.');
      self::assertSame($thread->getThreadState(), $this->outputs($this->runTool('bakers_thread_read', ['thread' => $thread->uuid()]))['state']);
    }
  }

  /**
   * An outsider learns nothing about the thread.
   */
  public function testUnreadable(): void {
    $thread = $this->thread('Hidden');
    $this->actAs('outsider', FALSE);
    foreach (['start', 'end', 'resume'] as $move) {
      $this->assertUnreadable('bakers_thread_' . $move, $thread);
    }
  }

  /**
   * A run of the thread that is over, but not closed yet.
   */
  private function endedRun(BbThread $thread): ThreadRun {
    $run = ThreadRun::create([
      'type' => 'thread',
      'thread_id' => $thread->id(),
      'conductor_id' => $this->runner->id(),
      'state' => 'done',
    ]);
    $run->save();
    return $run;
  }

}
