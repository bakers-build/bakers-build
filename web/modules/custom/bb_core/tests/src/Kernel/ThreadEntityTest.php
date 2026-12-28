<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\bb_core\Entity\BbThread;
use Drupal\bb_core\Entity\ThreadRun;
use Drupal\bb_core\Entity\TicketRun;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * What a thread and the two kinds of run hold, and what they refuse.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ThreadEntityTest extends ClaimKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Validation refuses references the account cannot see.
    $admin = User::load(1);
    self::assertInstanceOf(User::class, $admin);
    $this->container->get('current_user')->setAccount($admin);
  }

  /**
   * A run created without a kind is a ticket run and returns its ticket.
   */
  public function testRunWithoutKindIsTicketRun(): void {
    $ticket = $this->seedAssignedTicket();

    $run = $this->reloadRun($this->seedRun($ticket, 'plan', 'running'));

    self::assertInstanceOf(TicketRun::class, $run);
    self::assertSame('ticket', $run->bundle());
    self::assertSame((int) $ticket->id(), $run->getTicketId());
    self::assertSame($ticket->id(), $run->getSubject()?->id());
  }

  /**
   * A thread run returns its thread.
   */
  public function testThreadRunReturnsItsThread(): void {
    $thread = $this->thread();
    $thread->save();

    $run = $this->newRun(['type' => 'thread', 'thread_id' => $thread->id()]);
    $run->save();

    self::assertInstanceOf(ThreadRun::class, $run);
    self::assertCount(0, $run->validate());
    self::assertInstanceOf(BbThread::class, $run->getSubject());
    self::assertSame($thread->id(), $run->getSubject()->id());
  }

  /**
   * A run with a ticket and a thread, or with neither, is refused.
   */
  public function testRunBelongsToExactlyOneSubject(): void {
    $thread = $this->thread();
    $thread->save();
    $ticket = $this->seedAssignedTicket();
    $both = ['ticket_id' => $ticket->id(), 'thread_id' => $thread->id()];

    self::assertCount(0, $this->newRun(['type' => 'ticket', 'ticket_id' => $ticket->id()])->validate());
    foreach (['ticket', 'thread'] as $type) {
      self::assertNotCount(0, $this->newRun(['type' => $type] + $both)->validate(), "$type run with both");
      self::assertNotCount(0, $this->newRun(['type' => $type])->validate(), "$type run with neither");
    }
    self::assertNotCount(0, $this->newRun(['type' => 'thread', 'ticket_id' => $ticket->id()])->validate(), 'thread run with a ticket');
  }

  /**
   * A thread starts new; its runner and ticket are of its own project.
   */
  public function testThreadRefusesAnotherProject(): void {
    $ticket = $this->seedAssignedTicket();
    $thread = $this->thread(['ticket_id' => $ticket->id()]);

    self::assertCount(0, $thread->validate());
    self::assertSame('new', $thread->get('state')->value);

    $etm = $this->container->get('entity_type.manager');
    $project = $etm->getStorage('bb_project')->create(['name' => 'other', 'key' => 'OTHER']);
    $project->save();
    $elsewhere = $this->thread(['project_id' => $project->id()]);
    self::assertSame(['conductor_id'], $this->violatedFields($elsewhere));
    $elsewhere->set('ticket_id', $ticket->id());
    self::assertSame(['conductor_id', 'ticket_id'], $this->violatedFields($elsewhere));
  }

  /**
   * An unsaved thread on the shared runner.
   *
   * @param array<string, mixed> $values
   *   Values that replace the defaults.
   */
  private function thread(array $values = []): BbThread {
    return BbThread::create($values + [
      'title' => 'Ask about the build',
      'project_id' => $this->conductor->get('project_id')->target_id,
      'conductor_id' => $this->conductor->id(),
      'owner_user_id' => $this->conductor->get('owner_user_id')->target_id,
    ]);
  }

  /**
   * An unsaved running run.
   *
   * @param array<string, mixed> $values
   *   The kind and its subject.
   */
  private function newRun(array $values): ContentEntityInterface {
    $run = $this->container->get('entity_type.manager')->getStorage('bb_run')->create($values + [
      'conductor_id' => $this->conductor->id(),
      'state' => 'running',
    ]);
    self::assertInstanceOf(ContentEntityInterface::class, $run);
    return $run;
  }

  /**
   * The fields a thread's validation complains about.
   *
   * @return list<string>
   *   The field names, sorted.
   */
  private function violatedFields(BbThread $thread): array {
    $fields = [];
    foreach ($thread->validate() as $violation) {
      $fields[] = explode('.', $violation->getPropertyPath())[0];
    }
    sort($fields);
    return $fields;
  }

}
