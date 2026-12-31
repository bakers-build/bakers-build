<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_change_log\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Database\Database;
use Drupal\Tests\bb_core\Kernel\ClaimKernelTestBase;
use Drupal\Tests\bb_core\Kernel\ThreadTestTrait;
use Drupal\bb_change_log\ChangeLog;
use Drupal\bb_core\Claim\ClaimNextResult;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Resource\ClaimNextResource;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * A claim with a number searches only what changed since.
 */
#[Group('bb_change_log')]
#[RunTestsInSeparateProcesses]
final class ClaimLastTest extends ClaimKernelTestBase {

  use ThreadTestTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = ['tool', 'bb_change_log', 'serialization', 'jsonapi', 'jsonapi_resources'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_machine');
    $this->installSchema('bb_change_log', ['bb_change_log']);
  }

  /**
   * The number that stands for everything so far.
   */
  private function current(): int {
    return $this->container->get(ChangeLog::class)->newest();
  }

  /**
   * Claims with a number.
   */
  private function claimSince(?int $last): ClaimNextResult {
    return $this->claimService->claimNextResult($this->conductor, last: $last);
  }

  /**
   * The id of the claimed ticket or thread.
   */
  private function claimed(?int $last): mixed {
    return $this->claimSince($last)->run?->getSubject()?->id();
  }

  /**
   * Without a change nothing is searched, so not even a claimable ticket.
   */
  public function testWithoutChangesNothingIsSearched(): void {
    $ticket = $this->seedAssignedTicket('working');
    $last = $this->current();
    // Something else on the site moves the number, not this project.
    $project = $this->conductor->get('project_id')->entity;
    self::assertInstanceOf(BbProjectInterface::class, $project);
    $etm = $this->container->get('entity_type.manager');
    $other = $etm->getStorage('bb_project')->create([
      'name' => 'other',
      'group_id' => $project->get('group_id')->target_id,
    ]);
    $other->save();
    $etm->getStorage('bb_ticket')->create([
      'title' => 'elsewhere',
      'workflow' => 'bb_work',
      'project_id' => $other->id(),
    ])->save();

    $first = $this->claimSince($last);
    self::assertNull($first->run);
    self::assertGreaterThan($last, $first->last);
    Database::startLog('claim');
    $again = $this->claimSince($first->last);
    $queries = array_column(Database::getLog('claim'), 'query');
    self::assertSame([NULL, $first->last], [$again->run, $again->last]);
    self::assertNotSame([], $queries);
    self::assertSame([], preg_grep('/bb_(ticket|thread|run)\b|semaphore|FOR UPDATE/', $queries));
    self::assertSame($ticket->id(), $this->claimed(NULL), 'A full search finds it.');
  }

  /**
   * New and changed tickets and waiting threads are found, others are not.
   */
  public function testFindsWhatChanged(): void {
    $unchanged = $this->seedAssignedTicket('working');
    $changed = $this->seedAssignedTicket('working');
    $last = $this->current();
    $changed->set('title', 'changed')->save();
    self::assertSame($changed->id(), $this->claimed($last));
    self::assertNull($this->claimed($last), 'Not the unchanged one.');

    $new = $this->seedAssignedTicket('working');
    self::assertSame($new->id(), $this->claimed($last));
    $last = $this->current();
    $thread = $this->waitingThread();
    self::assertSame($thread->id(), $this->claimed($last));
    self::assertSame($unchanged->id(), $this->claimed(NULL));
  }

  /**
   * A ticket is found when what held it back is gone.
   */
  public function testFindsWhatChangesSetFree(): void {
    $blocker = $this->seedAssignedTicket('working');
    $blocker->set('conductor_id', NULL)->save();
    $blocked = $this->seedAssignedTicket('working');
    $blocked->set('blocked_by', [$blocker->id()])->save();
    $empty = $this->claimSince(NULL);
    self::assertNull($empty->run);
    $blocker = $this->reloadTicket($blocker);
    $blocker->set('state', 'done')->save();
    self::assertSame($blocked->id(), $this->claimed($empty->last));

    $last = $this->current();
    $run = $this->container->get('entity_type.manager')->getStorage('bb_run')->loadByProperties(['ticket_id' => $blocked->id()]);
    $run = reset($run);
    self::assertInstanceOf(BbRunInterface::class, $run);
    self::assertNull($this->claimed($last));
    $run->set('state', 'done')->save();
    $this->current();
    self::assertSame(['bb_run' => [(int) $run->id()]], $this->container->get(ChangeLog::class)->changedSince((int) $this->conductor->get('project_id')->target_id, $last));
    self::assertSame($blocked->id(), $this->claimed($last), 'Its run has ended.');
  }

  /**
   * A ticket is found when its run was deleted, which no longer names it.
   */
  public function testFindsTheTicketOfDeletedRuns(): void {
    $ticket = $this->seedAssignedTicket('working');
    $run = $this->claimSince(NULL)->run;
    self::assertNotNull($run);
    $last = $this->current();
    self::assertNull($this->claimed($last));
    $run->delete();
    self::assertSame($ticket->id(), $this->claimed($last));
  }

  /**
   * A ticket is found when someone asked to retry its failed runs.
   */
  public function testFindsTheTicketToRetry(): void {
    $ticket = $this->seedAssignedTicket('working');
    for ($i = 0; $i < 3; $i++) {
      $this->seedRun($ticket, 'working', 'failed');
    }
    $empty = $this->claimSince(NULL);
    self::assertNull($empty->run);
    $this->container->get('bb_core.ticket_retry')->request($ticket);
    self::assertSame($ticket->id(), $this->claimed($empty->last));
  }

  /**
   * The place a claim takes on the machine changes the ticket.
   */
  public function testTellsThePlaceTaken(): void {
    $machine = $this->container->get('entity_type.manager')->getStorage('bb_machine')->create([
      'name' => 'place',
      'host_key' => 'place',
      'max_parallel' => 1,
      'owner_user_id' => $this->conductor->get('owner_user_id')->target_id,
    ]);
    $machine->save();
    $this->conductor->set('machine', $machine->id())->save();
    $ticket = $this->seedAssignedTicket('working');
    $last = $this->current();
    $run = $this->claimSince(NULL)->run;
    self::assertNotNull($run);
    $this->current();
    self::assertEquals(
      ['bb_ticket' => [$ticket->id()], 'bb_run' => [$run->id()]],
      $this->container->get(ChangeLog::class)->changedSince((int) $this->conductor->get('project_id')->target_id, $last),
    );
  }

  /**
   * A ticket is found when the thread on its branch let go of it.
   */
  public function testFindsTheTicketOnTheBranchOfAnEndedThread(): void {
    $thread = $this->waitingWorktreeThread();
    $ticket = $this->seedAssignedTicket();
    $ticket->set('branch_name', $thread->get('branch_name')->value)->save();
    $run = $this->claimThread($thread);
    $this->threads()->end($this->reloadThread($thread), $this->runnerOwner());
    $empty = $this->claimSince(NULL);
    self::assertNull($empty->run);
    // Writes the run alone, not the thread.
    $this->reloadRun($run)->markClosed(1)->save();
    self::assertSame($ticket->id(), $this->claimed($empty->last));
  }

  /**
   * A number the log cannot answer from searches everything.
   */
  public function testAnUnusableNumberSearchesEverything(): void {
    foreach ([-1, PHP_INT_MAX] as $last) {
      $ticket = $this->seedAssignedTicket('working');
      self::assertSame($ticket->id(), $this->claimed($last));
    }
  }

  /**
   * Who may not claim is told nothing.
   */
  public function testTellsNoNumberWithoutTheRightToClaim(): void {
    self::assertNotNull($this->claimSince(NULL)->last);
    $this->conductor->set('active', FALSE)->save();
    self::assertNull($this->claimSince(NULL)->last);
    $this->conductor->set('active', TRUE)->save();
    $this->loseAccess();
    self::assertNull($this->claimSince(NULL)->last);
  }

  /**
   * A full machine gets no number: a place may free up in another project.
   */
  public function testFullMachineGetsNoNumber(): void {
    $machine = $this->container->get('entity_type.manager')->getStorage('bb_machine')->create([
      'name' => 'full',
      'host_key' => 'full',
      'max_parallel' => 1,
      'owner_user_id' => $this->conductor->get('owner_user_id')->target_id,
    ]);
    $machine->save();
    $this->conductor->set('machine', $machine->id())->save();
    $this->seedAssignedTicket('working');
    $this->seedAssignedTicket('working');
    self::assertNotNull($this->claimSince(NULL)->run);
    $full = $this->claimSince(NULL);
    self::assertNotNull($full->capacity);
    self::assertNull($full->last);
  }

  /**
   * The endpoint reads the attribute and answers with the header.
   */
  public function testEndpointTakesAndGivesTheNumber(): void {
    $resource = new ClaimNextResource($this->container->get('entity_type.manager'), $this->runnerOwner(), $this->claimService, $this->container->get('bb_core.conductor_registrar'));
    $answer = static function (array $attributes) use ($resource): array {
      $response = $resource->process(Request::create('/jsonapi/bakers/claim-next', 'POST', [], [], [], [],
        Json::encode(['data' => ['attributes' => ['conductor_id' => 'node-base'] + $attributes]])));
      return [$response->getStatusCode(), $response->headers->get('X-Bakers-Last')];
    };
    $last = (string) $this->current();
    self::assertSame([204, $last], $answer([]));
    self::assertSame([204, $last], $answer(['last' => 'not a number']));
    // Not searched, so the claimable ticket stays.
    $this->seedAssignedTicket('working');
    $last = $this->current();
    self::assertSame([204, (string) $last], $answer(['last' => $last]));
  }

}
