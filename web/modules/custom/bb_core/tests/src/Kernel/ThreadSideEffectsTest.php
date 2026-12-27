<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\bb_core\Account\AccountDeletion;
use Drupal\bb_core\BbMeasurementInterface;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * What a thread leaves alone, and what deleting around it does.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ThreadSideEffectsTest extends ClaimKernelTestBase {

  use ThreadTestTrait;

  /**
   * Without its runner a thread is over for good but stays listed.
   */
  public function testDeletedRunnerEndsItsThreads(): void {
    $waiting = $this->waitingThread();
    $running = $this->waitingThread();
    $run = $this->claimThread($running);
    $owner = $this->runnerOwner();

    $this->conductor->delete();

    foreach ([$waiting, $running] as $thread) {
      self::assertSame('ended', $this->threadState($thread));
      self::assertNull($this->stored($thread)?->get('conductor_id')->entity);
      $this->expectRefusal(fn () => $this->threads()->continue($thread, $owner));
    }
    self::assertSame('cancelled', $this->runState($run));
  }

  /**
   * A thread outlives its ticket, and closing the ticket does not touch it.
   */
  public function testTicketLeavesItsThreadAlone(): void {
    $ticket = $this->seedAssignedTicket('working');
    $thread = $this->threads()->create($this->runnerOwner(), $this->conductor, 'About it', $ticket);
    $this->threads()->start($thread, $this->runnerOwner());
    $run = $this->claimThread($thread);

    $ticket->set('state', 'cancelled')->save();
    self::assertTrue((bool) $this->reloadTicket($ticket)->get('closed')->value);
    self::assertSame('running', $this->threadState($thread));

    $ticket->delete();
    self::assertSame('running', $this->threadState($thread));
    self::assertSame('claimed', $this->runState($run));
    self::assertTrue($this->stored($thread)?->get('ticket_id')->isEmpty());
  }

  /**
   * A project takes its threads and their runs with it.
   */
  public function testDeletedProjectTakesItsThreads(): void {
    $thread = $this->waitingThread();
    $run = $this->claimThread($thread);
    $project = $thread->get('project_id')->entity;
    self::assertNotNull($project);

    $project->delete();

    self::assertNull($this->stored($thread));
    self::assertNull($this->stored($run));
  }

  /**
   * Deleting the owner's account ends their threads, which stay listed.
   */
  public function testDeletedAccountEndsItsThreads(): void {
    $this->installEntitySchema('bb_machine');
    $machine = $this->container->get('entity_type.manager')->getStorage('bb_machine')
      ->create(['name' => 'm', 'host_key' => 'm', 'owner_user_id' => $this->runnerOwner()->id()]);
    $machine->save();
    // Its run history keeps the machine and the runner.
    $this->seedRun($this->seedAssignedTicket(), 'plan', 'done');
    $this->conductor->set('machine', $machine->id())->set('status', 'offline')->save();
    $thread = $this->waitingThread();
    $admin = User::load(1);
    self::assertNotNull($admin);
    $deletion = $this->container->get(AccountDeletion::class);

    self::assertSame(1, $deletion->effects($this->runnerOwner())['authored']['bb_thread'] ?? NULL);
    $deletion->delete($this->runnerOwner(), $admin);

    self::assertSame('ended', $this->threadState($thread));
    self::assertNotNull($this->stored($this->conductor));
  }

  /**
   * Figures over runs count ticket runs only.
   */
  public function testFiguresLeaveThreadRunsOut(): void {
    $this->claimThread($this->waitingThread())->set('tokens', 500)->save();
    $this->seedRun($this->seedAssignedTicket(), 'plan', 'done')->set('tokens', 20)->save();
    $measurement = $this->createMock(BbMeasurementInterface::class);
    $measurement->method('getSource')->willReturn(['entity_type' => 'bb_run', 'time_field' => 'created']);
    $measurement->method('getOperation')->willReturn(['type' => 'sum', 'field' => 'tokens']);
    $measurement->method('getPredicates')->willReturn([]);
    $measurement->method('getBindings')->willReturn([]);
    $query = $this->container->get('bb_core.measurement_query');
    $now = $this->container->get('datetime.time')->getRequestTime() + 60;

    self::assertSame(1, $query->count($measurement, [], 0, $now));
    self::assertSame(20, $query->sum($measurement, [], 0, $now));
  }

  /**
   * The stored entity, or NULL once it is gone.
   */
  private function stored(ContentEntityInterface $entity): ?ContentEntityInterface {
    $stored = $this->container->get('entity_type.manager')->getStorage($entity->getEntityTypeId())->loadUnchanged($entity->id());
    self::assertTrue($stored === NULL || $stored instanceof ContentEntityInterface);
    return $stored;
  }

  /**
   * Asserts that the move is refused.
   *
   * @param callable(): \Drupal\bb_core\Entity\BbThread $move
   *   The move.
   */
  private function expectRefusal(callable $move): void {
    try {
      $move();
      self::fail('The move must be refused.');
    }
    catch (\InvalidArgumentException) {
      $this->addToAssertionCount(1);
    }
  }

}
