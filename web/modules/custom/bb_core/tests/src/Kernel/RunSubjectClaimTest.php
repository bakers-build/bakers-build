<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\bb_core\Claim\ClaimConflictException;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_run_subject_test\Entity\TestSubject;
use Drupal\bb_run_subject_test\TestSubjectClaimService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Takes a subject that is not a ticket through the shared claim and run end.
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
   * The claim service of the test subject.
   */
  private TestSubjectClaimService $subjectClaim;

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
    $this->subjectClaim = new TestSubjectClaimService(
      $this->container->get('entity_type.manager'),
      $this->container->get('datetime.time'),
      $this->container->get('lock'),
      $this->container->get('database'),
      $this->container->get('bb_core.conductor_owner_access'),
      $this->container->get('bb_core.active_runs'),
    );
    $this->subject = TestSubject::create(['project_id' => $this->conductor->get('project_id')->target_id]);
    $this->subject->save();
  }

  /**
   * A claimed run belongs to its subject and carries no ticket.
   */
  public function testClaimedRunReturnsItsSubject(): void {
    $run = $this->subjectClaim->claimNext($this->conductor);

    self::assertInstanceOf(BbRunInterface::class, $run);
    $run = $this->reloadRun($run);
    self::assertSame('claimed', $run->getRunState());
    self::assertSame('open', $run->get('state_at_start')->value);
    self::assertInstanceOf(TestSubject::class, $run->getSubject());
    self::assertSame($this->subject->id(), $run->getSubject()->id());
    self::assertNull($run->getTicket());
  }

  /**
   * A subject with an active run is refused and keeps that one run.
   */
  public function testSecondClaimIsRefused(): void {
    $run = $this->subjectClaim->claim($this->subject, $this->conductor);

    self::assertNull($this->subjectClaim->claimNext($this->conductor));
    try {
      $this->subjectClaim->claim($this->subject, $this->conductor);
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
    $run = $this->subjectClaim->claim($this->subject, $this->conductor);
    $run->set('claim_expires_at', 1)->save();

    $next = $this->subjectClaim->claimNext($this->conductor);

    self::assertSame('expired', $this->reloadRun($run)->getRunState());
    self::assertInstanceOf(BbRunInterface::class, $next);
    self::assertNotSame($run->id(), $next->id());
  }

  /**
   * The run ends once its subject has left the state it started in.
   */
  public function testRunEndsWhenTheSubjectMovesOn(): void {
    $run = $this->subjectClaim->claim($this->subject, $this->conductor);

    self::assertSame([], $this->subjectClaim->closeRunsForState($this->subject));
    $this->subject->set('phase', 'answered')->save();

    self::assertSame([(int) $run->id()], $this->subjectClaim->closeRunsForState($this->subject));
    self::assertSame('done', $this->reloadRun($run)->getRunState());
  }

}
