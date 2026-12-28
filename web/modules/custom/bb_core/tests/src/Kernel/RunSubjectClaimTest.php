<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\bb_core\Claim\ClaimConflictException;
use Drupal\bb_core\Claim\MachineCapacityException;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\RunSubjectInterface;
use Drupal\bb_run_subject_test\Entity\TestSubject;
use Drupal\bb_run_subject_test\TestSubjectClaimRules;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Takes a subject that is not a ticket through the one claim and run end.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class RunSubjectClaimTest extends ClaimKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = ['bb_run_subject_test'];

  /**
   * The subject to claim.
   */
  private TestSubject $subject;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_test_subject');
    $this->subject = TestSubject::create(['project_id' => $this->conductor->get('project_id')->target_id]);
    $this->subject->save();
  }

  /**
   * A claimed run belongs to its subject and carries no ticket.
   */
  public function testClaimedRunReturnsItsSubject(): void {
    $run = $this->claimService->claimNext($this->conductor);

    self::assertInstanceOf(BbRunInterface::class, $run);
    $run = $this->reloadRun($run);
    self::assertSame('claimed', $run->getRunState());
    self::assertSame('open', $run->get('state_at_start')->value);
    self::assertInstanceOf(TestSubject::class, $run->getSubject());
    self::assertSame($this->subject->id(), $run->getSubject()->id());
    self::assertTrue($run->get('ticket_id')->isEmpty());
  }

  /**
   * A subject with an active run is refused and keeps that one run.
   */
  public function testSecondClaimIsRefused(): void {
    $run = $this->claimService->claim($this->subject, $this->conductor);

    self::assertNull($this->claimService->claimNext($this->conductor));
    try {
      $this->claimService->claim($this->subject, $this->conductor);
      self::fail('The second claim was not refused.');
    }
    catch (ClaimConflictException $e) {
      self::assertStringContainsString('an active run exists', $e->getMessage());
    }
    self::assertSame('claimed', $this->reloadRun($run)->getRunState());
  }

  /**
   * A claim that never started lapses, and the subject is claimed anew.
   */
  public function testLapsedClaimExpires(): void {
    $run = $this->claimService->claim($this->subject, $this->conductor);
    $run->set('claim_expires_at', 1)->save();

    $next = $this->claimService->claimNext($this->conductor);

    self::assertSame('expired', $this->reloadRun($run)->getRunState());
    self::assertInstanceOf(BbRunInterface::class, $next);
    self::assertNotSame($run->id(), $next->id());
  }

  /**
   * The run ends once its subject has left the state it started in.
   */
  public function testRunEndsWhenTheSubjectMovesOn(): void {
    $run = $this->claimService->claim($this->subject, $this->conductor);

    self::assertSame([], $this->claimService->closeRunsForState($this->subject));
    $this->subject->set('phase', 'answered')->save();

    self::assertSame([(int) $run->id()], $this->claimService->closeRunsForState($this->subject));
    self::assertSame('done', $this->reloadRun($run)->getRunState());
  }

  /**
   * One service hands out tickets and other subjects alike.
   */
  public function testOneClaimHandsOutEveryKind(): void {
    $ticket = $this->seedAssignedTicket();

    $runs = [$this->claimService->claimNext($this->conductor), $this->claimService->claimNext($this->conductor)];

    $claimed = [];
    foreach ($runs as $run) {
      self::assertInstanceOf(BbRunInterface::class, $run);
      $subject = $this->reloadRun($run)->getSubject();
      self::assertInstanceOf(RunSubjectInterface::class, $subject);
      $claimed[$subject->getEntityTypeId()] = $subject->id();
    }
    self::assertEquals(['bb_ticket' => $ticket->id(), 'bb_test_subject' => $this->subject->id()], $claimed);
    self::assertNull($this->claimService->claimNext($this->conductor));
  }

  /**
   * A machine without a free place holds back tickets only.
   */
  public function testFullMachineHoldsBackOnlyTickets(): void {
    $this->installEntitySchema('bb_machine');
    $machine = $this->container->get('entity_type.manager')->getStorage('bb_machine')->create([
      'name' => 'full',
      'host_key' => 'full',
      'owner_user_id' => $this->conductor->get('owner_user_id')->target_id,
      'max_parallel' => 1,
    ]);
    $machine->save();
    $this->conductor->set('machine', $machine->id())->save();
    $this->claimService->claim($this->seedAssignedTicket(), $this->conductor);
    $waiting = $this->seedAssignedTicket();

    $run = $this->claimService->claimNext($this->conductor);

    self::assertInstanceOf(BbRunInterface::class, $run);
    self::assertInstanceOf(TestSubject::class, $run->getSubject());
    $next = $this->claimService->claimNextResult($this->conductor);
    self::assertNull($next->run);
    self::assertInstanceOf(MachineCapacityException::class, $next->capacity);
    self::assertFalse($this->container->get('bb_core.active_runs')->has($waiting));
  }

  /**
   * A failure after the run was created undoes the run.
   */
  public function testFailureAfterRunCreationLeavesNoRun(): void {
    $rules = $this->container->get('bb_run_subject_test.claim_rules');
    self::assertInstanceOf(TestSubjectClaimRules::class, $rules);
    $rules->failAfterRunCreated = TRUE;

    $this->assertClaimRefused($this->subject, 'the step after run creation failed');
  }

  /**
   * A subject of a kind without rules is refused.
   */
  public function testSubjectWithoutRulesIsRefused(): void {
    $subject = $this->createStub(RunSubjectInterface::class);
    $subject->method('getEntityTypeId')->willReturn('bb_unruled');

    $this->assertClaimRefused($subject, 'no claim rules for bb_unruled');
  }

  /**
   * Asserts that a claim is refused for this reason and stores no run.
   */
  private function assertClaimRefused(RunSubjectInterface $subject, string $reason): void {
    try {
      $this->claimService->claim($subject, $this->conductor);
      self::fail('The claim was not refused.');
    }
    catch (ClaimConflictException $e) {
      self::assertStringContainsString($reason, $e->getMessage());
    }
    $runs = $this->container->get('entity_type.manager')->getStorage('bb_run')->getQuery()->accessCheck(FALSE)->execute();
    self::assertSame([], $runs);
  }

}
