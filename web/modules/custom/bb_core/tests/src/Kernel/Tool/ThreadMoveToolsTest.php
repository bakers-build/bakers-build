<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\bb_core\Entity\BbThread;
use Drupal\state_machine\Event\WorkflowTransitionEvent;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Covers bakers_thread_start and bakers_thread_end.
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
   * A label renamed while the thread starts ends it too.
   */
  public function testLabelRenamedDuringStartEndsThread(): void {
    $label = $this->term('label', 'agent:sonnet');
    $thread = $this->thread('Ask');
    $thread->set('labels', [$label->id()])->save();
    // Dispatched when the labels are checked and the thread is not saved yet.
    $this->container->get('event_dispatcher')->addListener('state_machine.pre_transition', static function (WorkflowTransitionEvent $event) use ($label): void {
      if ($event->getTransition()->getId() === 'start') {
        $label->set('name', 'agent:opus')->save();
      }
    });

    $input = ['thread' => $thread->uuid()];
    $this->outputs($this->runTool('bakers_thread_start', $input));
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
    ];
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
    foreach (['start', 'end'] as $move) {
      $this->assertUnreadable('bakers_thread_' . $move, $thread);
    }
  }

}
