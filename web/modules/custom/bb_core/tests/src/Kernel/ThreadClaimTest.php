<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\bb_core\Claim\ClaimConflictException;
use Drupal\bb_core\Claim\RunClaimService;
use Drupal\bb_core\Claim\ThreadClaimRules;
use Drupal\bb_core\Entity\BbTerm;
use Drupal\bb_core\Entity\BbThread;
use Drupal\bb_core\Entity\BbVocabulary;
use Drupal\bb_core\Entity\ThreadRun;
use Drupal\bb_core\Entity\TicketRun;
use Drupal\bb_core\Resource\ClaimNextResource;
use Drupal\bb_core\RunLog\RunLogPolicy;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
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
  public function testTooOldRunnerEndsWorktreeThreadWithTheReason(): void {
    $thread = $this->waitingWorktreeThread();

    self::assertSame(204, $this->claimResource()->process($this->claimRequest(['accepts_threads' => TRUE]))->getStatusCode());

    self::assertSame('ended', $this->threadState($thread));
    $run = $this->newestRun($thread);
    self::assertSame(['failed', TRUE], [$run->getRunState(), $run->isClosed()]);
    self::assertStringContainsString('Update the runner', (string) $run->failureReason());
  }

  /**
   * Labels do not leave such a thread waiting without a reason.
   *
   * @param array<string, bool> $accepts
   *   What the runner sends beside accepts_threads.
   */
  #[TestWith([[]])]
  #[TestWith([['accepts_thread_labels' => TRUE]])]
  #[TestWith([['accepts_thread_worktrees' => TRUE]])]
  public function testTooOldRunnerEndsLabelledWorktreeThread(array $accepts): void {
    $thread = $this->threads()->create($this->runnerOwner(), $this->conductor, 'Try it out', NULL, [], TRUE);
    $thread->set('labels', [$this->label('agent:sonnet')->id()])->save();
    $this->threads()->start($thread, $this->runnerOwner());

    self::assertSame(204, $this->claimResource()->process($this->claimRequest(['accepts_threads' => TRUE] + $accepts))->getStatusCode());

    self::assertSame('ended', $this->threadState($thread));
    self::assertStringContainsString('Update the runner', (string) $this->newestRun($thread)->failureReason());
  }

  /**
   * A current runner gets the worktree thread, an old one still any other.
   */
  public function testWorktreeThreadGoesToRunnerThatMakesWorktrees(): void {
    $accepts = ['accepts_threads' => TRUE];
    $this->waitingThread();
    self::assertSame(201, $this->claimResource()->process($this->claimRequest($accepts))->getStatusCode());
    $thread = $this->waitingWorktreeThread();
    self::assertSame(201, $this->claimResource()->process($this->claimRequest($accepts + ['accepts_thread_worktrees' => TRUE]))->getStatusCode());
    self::assertSame('running', $this->threadState($thread));
  }

  /**
   * A runner that does not know resume would open a new conversation.
   */
  public function testTooOldRunnerEndsResumedThreadWithTheReason(): void {
    $accepts = ['accepts_threads' => TRUE, 'accepts_thread_labels' => TRUE, 'accepts_thread_worktrees' => TRUE];
    $claim = fn (array $attributes): int => $this->claimResource()->process($this->claimRequest($accepts + $attributes))->getStatusCode();
    foreach ([$this->waitingThread(), $this->waitingWorktreeThread()] as $thread) {
      self::assertSame(201, $claim([]), 'A first start needs no attribute.');
      $this->endAndClose($this->newestRun($thread));

      $this->threads()->resume($thread, $this->runnerOwner());
      self::assertSame(204, $claim(['accepts_thread_resume' => 'yes']));
      self::assertSame('ended', $this->threadState($thread));
      $run = $this->newestRun($thread);
      self::assertSame(['failed', TRUE], [$run->getRunState(), $run->isClosed()]);
      self::assertStringContainsString('Update the runner', (string) $run->failureReason());

      $this->threads()->resume($thread, $this->runnerOwner());
      self::assertSame(201, $claim(['accepts_thread_resume' => TRUE]));
      self::assertSame('running', $this->threadState($thread));
      $this->endAndClose($this->newestRun($thread));
    }
  }

  /**
   * A runner that would ignore the context does not open the thread.
   */
  public function testTooOldRunnerEndsThreadWithContextWithTheReason(): void {
    $accepts = ['accepts_threads' => TRUE, 'accepts_thread_resume' => TRUE];
    $claim = fn (array $attributes): int => $this->claimResource()->process($this->claimRequest($accepts + $attributes))->getStatusCode();
    $start = fn (): BbThread => $this->threads()->start($this->threads()->create($this->runnerOwner(), $this->conductor, 'Ask', context: 'Settled: a'), $this->runnerOwner());

    $thread = $start();
    self::assertSame(204, $claim(['accepts_thread_context' => 'yes']));
    self::assertSame('ended', $this->threadState($thread));
    $run = $this->newestRun($thread);
    self::assertSame(['failed', TRUE], [$run->getRunState(), $run->isClosed()]);
    self::assertStringContainsString('too old to start a thread with context', (string) $run->failureReason());

    $thread = $start();
    self::assertSame(201, $claim(['accepts_thread_context' => TRUE]));
    $this->endAndClose($this->newestRun($thread));
    // A resume sends no context, so the runner need not know it.
    $this->threads()->resume($thread, $this->runnerOwner());
    self::assertSame(201, $claim([]));
  }

  /**
   * A ticket on a thread's branch waits until its runner let go of it.
   */
  public function testTicketWaitsForTheThreadOnItsBranch(): void {
    $thread = $this->waitingWorktreeThread();
    $ticket = $this->seedAssignedTicket();
    $ticket->set('branch_name', $thread->get('branch_name')->value)->save();
    $run = $this->claimThread($thread);
    $claimed = fn (): mixed => $this->claimService->claimNext($this->conductor)?->getSubject()?->id();
    self::assertNull($claimed(), 'The thread runs.');

    $this->threads()->end($this->reloadThread($thread), $this->runnerOwner());
    self::assertNull($claimed(), 'Its runner did not close the run yet.');

    $this->reloadRun($run)->markClosed(1)->save();
    self::assertSame($ticket->id(), $claimed());
  }

  /**
   * A thread on another branch, or one whose runner is gone, holds nothing.
   */
  public function testOnlyTheThreadOfTheSameBranchHoldsTheTicket(): void {
    $thread = $this->waitingWorktreeThread();
    $free = $this->seedAssignedTicket();
    $this->claimService->claim($free, $this->conductor);
    self::assertSame('waiting', $this->threadState($thread));

    $other = $this->createConductor($this->runnerOwner(), 'node-gone');
    $thread = $this->threads()->create($this->runnerOwner(), $other, 'Gone', NULL, [], TRUE);
    $this->threads()->start($thread, $this->runnerOwner());
    $this->claimService->claim($thread, $other);
    $ticket = $this->seedAssignedTicket();
    $ticket->set('branch_name', $thread->get('branch_name')->value)->save();
    $other->delete();
    self::assertInstanceOf(TicketRun::class, $this->claimService->claim($this->reloadTicket($ticket), $this->conductor));
  }

  /**
   * A client that would ignore labels gets only threads without them.
   */
  public function testEndpointKeepsLabelledThreadsFromOldClients(): void {
    $label = $this->label('agent:sonnet');
    $labelled = $this->waitingThread();
    $labelled->set('labels', [$label->id()])->save();
    $plain = $this->waitingThread();
    $states = fn (): array => [$this->threadState($labelled), $this->threadState($plain)];

    foreach ([[], ['accepts_thread_labels' => 'yes']] as $attributes) {
      $this->claimResource()->process($this->claimRequest(['accepts_threads' => TRUE] + $attributes));
      self::assertSame(['waiting', 'running'], $states());
    }
    $this->claimResource()->process($this->claimRequest(['accepts_threads' => TRUE, 'accepts_thread_labels' => TRUE]));
    self::assertSame(['running', 'running'], $states());
  }

  /**
   * Also a thread that starts while the old client's claim is under way.
   */
  public function testThreadStartedDuringClaimIsKeptFromOldClient(): void {
    $labelled = $this->threads()->create($this->runnerOwner(), $this->conductor, 'Ask');
    $labelled->set('labels', [$this->label('agent:sonnet')->id()])->save();
    $start = fn () => $this->threads()->start($labelled, $this->runnerOwner());
    $get = $this->container->get(...);
    // The claim asks for its rules after the endpoint has read the request.
    $rules = new class($start, $get('bb_core.thread_claim_rules')) implements \IteratorAggregate {

      public function __construct(private ?\Closure $start, private readonly ThreadClaimRules $rules) {}

      /**
       * {@inheritdoc}
       */
      public function getIterator(): \Iterator {
        [$start, $this->start] = [$this->start, NULL];
        $start?->__invoke();
        yield $this->rules;
      }

    };
    $this->claimService = new RunClaimService($get('entity_type.manager'), $get('datetime.time'), $get('lock'), $get('database'), $get('bb_core.conductor_owner_access'), $get('bb_core.active_runs'), $rules);

    $response = $this->claimResource()->process($this->claimRequest(['accepts_threads' => TRUE]));

    self::assertSame([204, 'waiting'], [$response->getStatusCode(), $this->threadState($labelled)]);
  }

  /**
   * Until its run starts, the runner may still read the labels.
   */
  #[TestWith(['rename'])]
  #[TestWith(['delete'])]
  public function testChangedLabelEndsClaimedThread(string $change): void {
    $label = $this->label('agent:sonnet');
    $runs = [];
    foreach (['claimed', 'running'] as $state) {
      $thread = $this->waitingThread();
      $thread->set('labels', [$label->id()])->save();
      $runs[$state] = $this->claimThread($thread);
    }
    $runs['running']->setRunState('running')->save();

    $change === 'delete' ? $label->delete() : $label->set('name', 'agent:opus')->save();

    $states = array_map(function (ThreadRun $run): array {
      $thread = $run->getSubject();
      self::assertInstanceOf(BbThread::class, $thread);
      return [$this->threadState($thread), $this->runState($run)];
    }, $runs);
    self::assertSame(['claimed' => ['ended', 'cancelled'], 'running' => ['running', 'running']], $states);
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
   * A saved label.
   */
  private function label(string $name): BbTerm {
    BbVocabulary::create(['id' => 'label', 'label' => 'label'])->save();
    $label = BbTerm::create(['vid' => 'label', 'name' => $name]);
    $label->save();
    return $label;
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
