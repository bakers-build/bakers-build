<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\bb_core\Claim\ClaimConflictException;
use Drupal\bb_core\Entity\BbThread;
use Drupal\bb_core\Entity\ThreadRun;
use Drupal\bb_core\Entity\TicketRun;
use Drupal\bb_core\Resource\ClaimNextResource;
use Drupal\bb_core\RunLog\RunLogPolicy;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * A runner claims its waiting threads through the one claim.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ThreadClaimTest extends ClaimKernelTestBase {

  use ThreadTestTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = ['serialization', 'jsonapi', 'jsonapi_resources'];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // The endpoint is built by hand here, so its service must be reachable.
    $container->getDefinition('jsonapi.entity_access_checker')->setPublic(TRUE);
  }

  /**
   * Threads come before tickets, and each thread is claimed once.
   */
  public function testThreadsAreClaimedBeforeTickets(): void {
    $ticket = $this->seedAssignedTicket();
    $thread = $this->waitingThread();

    $first = $this->claimService->claimNext($this->conductor);
    $second = $this->claimService->claimNext($this->conductor);

    self::assertInstanceOf(ThreadRun::class, $first);
    self::assertSame($thread->id(), $first->getSubject()?->id());
    self::assertSame('claimed', $first->getRunState());
    self::assertSame($this->conductor->get('owner_user_id')->target_id, $first->get('owner_user_id')->target_id);
    self::assertInstanceOf(TicketRun::class, $second);
    self::assertSame($ticket->id(), $second->getSubject()?->id());
    self::assertNull($this->claimService->claimNext($this->conductor));
  }

  /**
   * Only a client that declares thread support gets one.
   */
  public function testEndpointGivesThreadsOnlyToAcceptingClients(): void {
    $thread = $this->waitingThread();
    $types = [];
    foreach ([[], ['accepts_threads' => FALSE], ['accepts_threads' => 'yes'], ['accepts_threads' => TRUE]] as $attributes) {
      $response = $this->claimResource()->process($this->claimRequest($attributes));
      $types[] = $response->getStatusCode();
    }
    self::assertSame([204, 204, 204, 201], $types);
    self::assertSame('running', $this->threadState($thread));
  }

  /**
   * A runner that is too old to make worktrees never opens such a thread.
   */
  public function testTooOldRunnerEndsAWorktreeThreadWithTheReason(): void {
    $thread = $this->waitingWorktreeThread();

    self::assertSame(204, $this->claimResource()->process($this->claimRequest(['accepts_threads' => TRUE]))->getStatusCode());

    self::assertSame('ended', $this->threadState($thread));
    $run = $this->newestRun($thread);
    self::assertSame(['failed', TRUE], [$run->getRunState(), $run->isClosed()]);
    self::assertStringContainsString('Update the runner', (string) $run->failureReason());
  }

  /**
   * A current runner gets the worktree thread, an old one still any other.
   */
  public function testWorktreeThreadGoesToARunnerThatMakesWorktrees(): void {
    $accepts = ['accepts_threads' => TRUE];
    $this->waitingThread();
    self::assertSame(201, $this->claimResource()->process($this->claimRequest($accepts))->getStatusCode());
    $thread = $this->waitingWorktreeThread();
    self::assertSame(201, $this->claimResource()->process($this->claimRequest($accepts + ['accepts_thread_worktrees' => TRUE]))->getStatusCode());
    self::assertSame('running', $this->threadState($thread));
  }

  /**
   * A ticket on a thread's branch waits until its runner let go of it.
   */
  public function testTicketWaitsForTheThreadOnItsBranch(): void {
    $thread = $this->waitingWorktreeThread();
    $ticket = $this->seedAssignedTicket();
    $ticket->set('branch_name', $thread->get('branch_name')->value)->save();
    $run = $this->claimThread($thread);
    self::assertNull($this->claimService->claimNext($this->conductor), 'The thread runs.');

    $this->threads()->end($this->reloadThread($thread), $this->runnerOwner());
    self::assertNull($this->claimService->claimNext($this->conductor), 'Its runner did not close the run yet.');

    $this->reloadRun($run)->markClosed(1)->save();
    self::assertSame($ticket->id(), $this->claimService->claimNext($this->conductor)?->getSubject()?->id());
  }

  /**
   * A thread on another branch, or one whose runner is gone, holds nothing.
   */
  public function testOnlyTheThreadOfTheSameBranchHoldsATicket(): void {
    $thread = $this->waitingWorktreeThread();
    $free = $this->seedAssignedTicket();
    $this->claimService->claim($free, $this->conductor);
    self::assertSame('waiting', $this->threadState($thread));

    $other = $this->createConductor($this->runnerOwner(), 'node-gone');
    $thread = $this->threads()->create($this->runnerOwner(), $other, 'Gone', NULL, TRUE);
    $this->threads()->start($thread, $this->runnerOwner());
    $this->claimService->claim($thread, $other);
    $ticket = $this->seedAssignedTicket();
    $ticket->set('branch_name', $thread->get('branch_name')->value)->save();
    $other->delete();
    self::assertInstanceOf(TicketRun::class, $this->claimService->claim($this->reloadTicket($ticket), $this->conductor));
  }

  /**
   * A thread held by the client is left out.
   */
  public function testExcludedThreadIsNotClaimed(): void {
    $thread = $this->waitingThread();

    self::assertNull($this->claimService->claimNextResult($this->conductor, NULL, [(string) $thread->uuid()])->run);
    self::assertSame('waiting', $this->threadState($thread));
  }

  /**
   * Another runner, also one of another project, gets nothing.
   */
  public function testOnlyItsOwnRunnerClaimsThreads(): void {
    $thread = $this->waitingThread();
    $sibling = $this->createConductor($this->runnerOwner(), 'node-sibling');
    $projects = $this->container->get('entity_type.manager')->getStorage('bb_project');
    $project = $projects->create(['name' => 'other', 'key' => 'OTHER']);
    $project->save();
    $foreign = $this->createConductor($this->runnerOwner(), 'node-foreign');
    $foreign->set('project_id', $project->id())->save();

    foreach ([$sibling, $foreign] as $conductor) {
      self::assertNull($this->claimService->claimNext($conductor));
      self::assertTrue($this->conflicts($thread, $conductor));
    }
    // A thread row that points at a runner of another project is refused too.
    $thread->set('conductor_id', $foreign->id())->save();
    self::assertTrue($this->conflicts($thread, $foreign));
    self::assertSame('waiting', $this->threadState($thread));
  }

  /**
   * The runner of an owner who lost the project claims nothing.
   */
  public function testOwnerWithoutAccessClaimsNoThread(): void {
    $thread = $this->waitingThread();
    $this->loseAccess();

    self::assertNull($this->claimService->claimNext($this->conductor));
    self::assertTrue($this->conflicts($thread, $this->conductor));
  }

  /**
   * Only a waiting thread is claimable.
   */
  public function testOnlyWaitingThreadsAreClaimed(): void {
    foreach (['new', 'running', 'ended'] as $state) {
      $thread = $this->threads()->create($this->runnerOwner(), $this->conductor, $state);
      $thread->set('state', $state)->save();
      self::assertNull($this->claimService->claimNext($this->conductor), $state);
      self::assertTrue($this->conflicts($thread, $this->conductor), $state);
    }
  }

  /**
   * A thread needs no place on its machine and takes none.
   */
  public function testThreadTakesNoPlaceOnTheMachine(): void {
    $this->installEntitySchema('bb_machine');
    $machine = $this->container->get('entity_type.manager')->getStorage('bb_machine')->create([
      'name' => 'full', 'host_key' => 'full', 'owner_user_id' => $this->runnerOwner()->id(), 'max_parallel' => 1,
    ]);
    $machine->save();
    $this->conductor->set('machine', $machine->id())->save();
    $this->waitingThread();
    self::assertSame('thread', $this->claimedKind());
    $this->seedAssignedTicket();
    self::assertSame('ticket', $this->claimedKind(), 'The thread left the place free.');
    $this->seedAssignedTicket();
    self::assertNotNull($this->claimService->claimNextResult($this->conductor)->capacity);

    $this->waitingThread();
    self::assertSame('thread', $this->claimedKind(), 'The full machine still takes a thread.');
  }

  /**
   * A thread's run never keeps a transcript; its error log stays.
   */
  public function testThreadRunKeepsNoTranscript(): void {
    $this->setSetting('feature_flags', [RunLogPolicy::FLAG => TRUE]);
    $thread_run = $this->claimThread($this->waitingThread());
    $ticket_run = $this->seedRun($this->seedAssignedTicket(), 'plan', 'running');
    foreach ([$thread_run, $ticket_run] as $run) {
      $run->set('log', 'the transcript')->set('error_log', 'it broke')->save();
    }

    self::assertTrue($this->reloadRun($ticket_run)->hasLog('log'), 'This workspace stores ticket transcripts.');
    self::assertFalse($this->reloadRun($thread_run)->hasLog('log'));
    self::assertSame('it broke', $this->reloadRun($thread_run)->readErrorLog());
  }

  /**
   * The newest run of the thread.
   */
  private function newestRun(BbThread $thread): ThreadRun {
    $runs = $this->container->get('entity_type.manager')->getStorage('bb_run')->loadByProperties(['thread_id' => $thread->id()]);
    $run = end($runs);
    self::assertInstanceOf(ThreadRun::class, $run);
    return $run;
  }

  /**
   * Whether a direct claim is refused.
   */
  private function conflicts(BbThread $thread, mixed $conductor): bool {
    try {
      $this->claimService->claim($thread, $conductor);
      return FALSE;
    }
    catch (ClaimConflictException) {
      return TRUE;
    }
  }

  /**
   * The claim endpoint, called by the runner's owner.
   */
  private function claimResource(): ClaimNextResource {
    $resource = new ClaimNextResource($this->container->get('entity_type.manager'), $this->runnerOwner(), $this->claimService, $this->container->get('bb_core.conductor_registrar'));
    $resource->setResourceTypeRepository($this->container->get('jsonapi.resource_type.repository'));
    $resource->setEntityAccessChecker($this->container->get('jsonapi.entity_access_checker'));
    $resource->setResourceResponseFactory($this->container->get('jsonapi_resources.resource_response_factory'));
    return $resource;
  }

  /**
   * A claim request of the shared runner.
   *
   * @param array<string, mixed> $attributes
   *   Attributes besides the runner id.
   */
  private function claimRequest(array $attributes): Request {
    return Request::create('/jsonapi/bakers/claim-next', 'POST', [], [], [], [],
      json_encode(['data' => ['attributes' => ['conductor_id' => 'node-base'] + $attributes]], JSON_THROW_ON_ERROR));
  }

  /**
   * The kind of run the runner's next claim gives, or NULL for none.
   */
  private function claimedKind(): ?string {
    return $this->claimService->claimNext($this->conductor)?->bundle();
  }

}
