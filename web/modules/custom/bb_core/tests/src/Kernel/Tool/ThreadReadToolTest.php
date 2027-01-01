<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\bb_core\Entity\BbThread;
use Drupal\bb_core\Entity\ThreadRun;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers bakers_thread_read.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ThreadReadToolTest extends ThreadToolTestBase {

  /**
   * {@inheritdoc}
   *
   * The run's error log is written to the private stream.
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('stream_wrapper.private', 'Drupal\Core\StreamWrapper\PrivateStream')
      ->addTag('stream_wrapper', ['scheme' => 'private']);
  }

  /**
   * A project member reads title, state, ticket and runner.
   */
  public function testMemberReadsThread(): void {
    $ticket = $this->ticket('TH-1');
    $thread = $this->thread('Ask');
    $thread->set('ticket_id', $ticket->id())->set('labels', [$this->term('label', 'agent:sonnet')->id()])->save();
    $this->actAs('colleague', TRUE);

    $out = $this->outputs($this->runTool('bakers_thread_read', ['thread' => $thread->uuid()]));

    unset($out['created']);
    self::assertSame([
      'uuid' => $thread->uuid(),
      'title' => 'Ask',
      'state' => 'new',
      'project' => $this->project->uuid(),
      'ticket' => $ticket->getIdentifier(),
      'conductor' => $this->runner->uuid(),
      'conductor_label' => 'My runner',
      'owner' => 'actor',
      'context' => NULL,
      'labels' => ['agent:sonnet'],
      'reason' => NULL,
      'branch' => NULL,
      'worktree' => NULL,
      'worktree_reason' => NULL,
    ], $out);
  }

  /**
   * A worktree the runner kept is shown with its path and the reason.
   */
  public function testMemberReadsWhereKeptWorktreeIs(): void {
    $thread = $this->thread('Build', 'running');
    $thread->set('branch_name', 'thread/0123456789ab')->save();
    $run = ThreadRun::create([
      'type' => 'thread',
      'thread_id' => $thread->id(),
      'conductor_id' => $this->runner->id(),
      'state' => 'running',
      'worktree_path' => '/work/thread',
    ]);
    $run->save();
    $this->actAs('colleague', TRUE);
    $read = fn (): array => array_intersect_key(
      $this->outputs($this->runTool('bakers_thread_read', ['thread' => $thread->uuid()])),
      ['branch' => 1, 'worktree' => 1, 'worktree_reason' => 1],
    );
    self::assertSame(['branch' => 'thread/0123456789ab', 'worktree' => NULL, 'worktree_reason' => NULL], $read());

    $run->set('worktree_kept', 'It has uncommitted files.')->save();

    self::assertSame([
      'branch' => 'thread/0123456789ab',
      'worktree' => '/work/thread',
      'worktree_reason' => 'It has uncommitted files.',
    ], $read());

    // A resume that was refused before it had a worktree.
    $refused = ThreadRun::create([
      'type' => 'thread',
      'thread_id' => $thread->id(),
      'conductor_id' => $this->runner->id(),
      'state' => 'failed',
    ]);
    $refused->save();
    self::assertSame('/work/thread', $read()['worktree']);

    $refused->set('worktree_path', '/work/thread')->save();
    self::assertNull($read()['worktree'], 'The newer run let go of it.');
  }

  /**
   * A member reads why the newest run failed; an outsider reads nothing.
   */
  public function testMemberReadsWhyTheThreadEnded(): void {
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    $thread = $this->thread('Ask', 'running');
    foreach (['Error: an older reason', "Error: no terminal
more"] as $log) {
      $run = ThreadRun::create([
        'type' => 'thread',
        'thread_id' => $thread->id(),
        'conductor_id' => $this->runner->id(),
        'state' => 'running',
      ]);
      $run->save();
      $run->setErrorLog($log)->setRunState('failed')->save();
    }

    $this->actAs('colleague', TRUE);
    $out = $this->outputs($this->runTool('bakers_thread_read', ['thread' => $thread->uuid()]));
    self::assertSame(['ended', 'no terminal'], [$out['state'], $out['reason']]);

    // Resumed: the old reason says nothing about the thread that waits now.
    $thread = $this->container->get('entity_type.manager')->getStorage('bb_thread')->loadUnchanged($thread->id());
    self::assertInstanceOf(BbThread::class, $thread);
    $thread->set('state', 'waiting')->save();
    $out = $this->outputs($this->runTool('bakers_thread_read', ['thread' => $thread->uuid()]));
    self::assertSame(['waiting', NULL], [$out['state'], $out['reason']]);

    $this->actAs('outsider', FALSE);
    $this->assertUnreadable('bakers_thread_read', $thread);
  }

  /**
   * A thread whose runner was deleted is still read.
   */
  public function testReadsThreadWithoutRunner(): void {
    $thread = $this->thread('Ask');
    $this->runner->delete();
    $out = $this->outputs($this->runTool('bakers_thread_read', ['thread' => $thread->uuid()]));
    self::assertSame(['ended', NULL, NULL], [$out['state'], $out['conductor'], $out['conductor_label']]);
    self::assertSame([], $out['labels']);
  }

  /**
   * An outsider learns nothing about the thread.
   */
  public function testUnreadable(): void {
    $thread = $this->thread('Hidden');
    $this->actAs('outsider', FALSE);
    $this->assertUnreadable('bakers_thread_read', $thread);
  }

}
