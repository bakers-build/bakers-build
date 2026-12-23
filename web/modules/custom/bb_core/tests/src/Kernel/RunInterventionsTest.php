<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\bb_core\Entity\BbCommentInterface;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Run\RunInterventions;
use Drupal\filter\Entity\FilterFormat;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Cancel, retry, re-dispatch and restart: who may, on which runs, all or none.
 */
#[Group('bb_core')]
final class RunInterventionsTest extends ClaimKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og', 'file', 'image',
    'link', 'text', 'filter', 'bb_core', 'bb_property_access_test',
  ];

  /**
   * The service under test.
   */
  private RunInterventions $interventions;

  /**
   * The base conductor's machine.
   */
  private BbMachineInterface $machine;

  /**
   * The owner of the machine and its conductors.
   */
  private UserInterface $owner;

  /**
   * An account that may edit every ticket and run; the current user.
   */
  private UserInterface $admin;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_machine');
    $owner = $this->conductor->get('owner_user_id')->entity;
    assert($owner instanceof UserInterface);
    $this->owner = $owner;
    $this->machine = $this->createMachine('workstation');
    $this->conductor->set('machine', $this->machine->id())->save();
    $admin = User::load(1);
    assert($admin instanceof UserInterface);
    $this->admin = $admin;
    $this->actAs($admin);
    $this->interventions = $this->container->get('bb_core.run_interventions');
  }

  /**
   * Cancel run is offered on claimed and running runs, a lapsed claim too.
   */
  public function testCancelIsOfferedOnOpenRunsOnly(): void {
    $ticket = $this->seedAssignedTicket('working');
    foreach (['claimed', 'running', 'failed', 'done', 'expired', 'cancelled'] as $state) {
      self::assertSame(in_array($state, ['claimed', 'running'], TRUE), $this->allowed(RunInterventions::CANCEL, $this->seedRun($ticket, 'working', $state)), $state);
    }
    self::assertTrue($this->allowed(RunInterventions::CANCEL, $this->lapsedClaim($ticket)), 'lapsed');
  }

  /**
   * Cancel logs who and why, and posts no comment.
   */
  public function testCancelLogsTheCause(): void {
    $ticket = $this->seedAssignedTicket('working');
    $runs = [$this->seedRun($ticket, 'working', 'running'), $this->lapsedClaim($ticket)];

    $cancelled = $this->interventions->cancel($runs, $this->admin, 'wrong branch');

    self::assertSame($this->ids($runs), $this->ids($cancelled));
    foreach ($runs as $run) {
      $run = $this->reloadRun($run);
      self::assertSame('cancelled', $run->getRunState());
      self::assertSame('cancelled by uid1-dummy: wrong branch', $run->getErrorLog());
    }
    self::assertSame('working', $this->reloadTicket($ticket)->getState()->getId());
    self::assertSame(0, $this->commentCount());
  }

  /**
   * One run that may not be cancelled leaves every run as it was.
   */
  public function testCancelIsAllOrNothing(): void {
    $active = $this->seedRun($this->seedAssignedTicket('working'), 'working', 'running');
    $done = $this->seedRun($this->seedAssignedTicket('working'), 'working', 'done');
    $this->assertRefused(fn () => $this->interventions->cancel([$active, $done], $this->admin, 'stop'), (string) $done->uuid());
    self::assertSame('running', $this->reloadRun($active)->getRunState());
    self::assertNull($this->reloadRun($active)->getErrorLog());
  }

  /**
   * Cancel decides on the stored run: one that failed meanwhile is refused.
   */
  public function testCancelRefusesRunThatFailedMeanwhile(): void {
    $held = $this->seedRun($this->seedAssignedTicket('working'), 'working', 'running');
    $this->container->get('database')->update('bb_run')->fields(['state' => 'failed'])->condition('id', $held->id())->execute();
    $this->container->get('entity_type.manager')->getStorage('bb_run')->resetCache();
    self::assertSame('running', $held->getRunState(), 'The caller still holds the old state.');

    $this->assertRefused(fn () => $this->interventions->cancel([$held], $this->admin, 'stop'), (string) $held->uuid());
    self::assertSame('failed', $this->reloadRun($held)->getRunState());
  }

  /**
   * The passed account decides, not the current user.
   */
  public function testActingAccountDecides(): void {
    $run = $this->seedRun($this->seedAssignedTicket('working'), 'working', 'running');
    [, $failed] = $this->failedRun();
    $guest = new AnonymousUserSession();
    $this->assertRefused(fn () => $this->interventions->cancel([$run], $guest, 'stop'));
    $this->assertRefused(fn () => $this->interventions->cancelSelected([$run], $guest, 'stop'));
    $this->assertRefused(fn () => $this->interventions->retry($failed, $guest));
    self::assertSame('running', $this->reloadRun($run)->getRunState());
    self::assertSame('failed', $this->reloadRun($failed)->getRunState());
  }

  /**
   * By ticket: every open run ends, else the failed run that parks the ticket.
   */
  public function testCancelForTicket(): void {
    $ticket = $this->seedAssignedTicket('working');
    $runs = [$this->seedRun($ticket, 'working', 'running'), $this->lapsedClaim($ticket)];
    self::assertSame($this->ids($runs), $this->ids($this->interventions->cancelForTicket($ticket, $this->admin, 'stop', 'T-1')));

    // Waiting after one failure, then parked after three.
    $breaker = $this->container->get('bb_core.failed_run_circuit_breaker');
    foreach ([1, 3] as $failures) {
      $parked = $this->seedAssignedTicket('working');
      $failed = [];
      for ($i = 0; $i < $failures; $i++) {
        $run = $this->seedRun($parked, 'working', 'failed');
        $run->setErrorLog('ddev start failed');
        $run->save();
        $failed[] = $run;
      }
      $newest = array_pop($failed);
      self::assertTrue($breaker->isTripped($parked));
      self::assertSame($this->ids([$newest]), $this->ids($this->interventions->cancelForTicket($parked, $this->admin, 'stop', 'T-2')));
      $stored = $this->reloadRun($newest);
      self::assertSame('cancelled', $stored->getRunState());
      self::assertSame("ddev start failed\ncancelled by uid1-dummy: stop", $stored->getErrorLog());
      foreach ($failed as $older) {
        self::assertSame('failed', $this->reloadRun($older)->getRunState());
      }
      self::assertFalse($breaker->isTripped($parked));
      $this->assertRefused(fn () => $this->interventions->cancelForTicket($parked, $this->admin, 'stop', 'T-2'), 'Ticket T-2 has no active run');
    }
    self::assertSame(0, $this->commentCount());
  }

  /**
   * Failed runs past their wait do not park the ticket: none is cancelled.
   */
  public function testCancelForTicketRefusesFailedRunsPastTheirWait(): void {
    $ticket = $this->seedAssignedTicket('working');
    $runs = [$this->seedRun($ticket, 'working', 'failed'), $this->seedRun($ticket, 'working', 'failed')];
    $this->container->get('database')->update('bb_run')
      ->fields(['changed' => $this->container->get('datetime.time')->getRequestTime() - 3600])
      ->condition('ticket_id', $ticket->id())
      ->execute();
    $this->container->get('entity_type.manager')->getStorage('bb_run')->resetCache();

    $this->assertRefused(fn () => $this->interventions->cancelForTicket($ticket, $this->admin, 'stop', 'T-1'), 'Ticket T-1 has no active run');
    foreach ($runs as $run) {
      self::assertSame('failed', $this->reloadRun($run)->getRunState());
    }
  }

  /**
   * A reader of the ticket ends neither its open nor its parked run.
   */
  public function testReaderCancelsNothing(): void {
    $etm = $this->container->get('entity_type.manager');
    $etm->getStorage('user_role')->create(['id' => 'viewer', 'label' => 'Viewer'])->save();
    Role::load('viewer')->grantPermissions(['view bb_ticket', 'view bb_project'])->save();
    $reader = $etm->getStorage('user')->create(['name' => 'reader', 'status' => 1, 'roles' => ['viewer']]);
    assert($reader instanceof UserInterface);
    $reader->save();
    $this->addMembership($this->project()->get('teams')->entity, $reader);
    $open = $this->seedAssignedTicket('working');
    $running = $this->seedRun($open, 'working', 'running');
    [$parked, $failed] = $this->failedRun();
    $this->actAs($reader);
    self::assertTrue($open->access('view', $reader));

    $this->assertRefused(fn () => $this->interventions->cancelForTicket($open, $reader, 'stop', 'T-1'), 'may not cancel run ' . $running->uuid());
    $this->assertRefused(fn () => $this->interventions->cancelForTicket($parked, $reader, 'stop', 'T-2'), 'may not cancel run ' . $failed->uuid());
    $this->assertRefused(fn () => $this->interventions->cancelSelected([$running], $reader, 'stop'), 'may not cancel run ' . $running->uuid());
    self::assertSame('running', $this->reloadRun($running)->getRunState());
    self::assertSame('failed', $this->reloadRun($failed)->getRunState());
  }

  /**
   * An agent, acting as its conductor's owner, cancels its own run.
   */
  public function testOwnerCancelsItsOwnRun(): void {
    $this->actAs($this->owner);
    $ticket = $this->seedAssignedTicket('working');
    $run = $this->seedRun($ticket, 'working', 'claimed');
    $this->interventions->cancelForTicket($ticket, $this->owner, 'blocked', 'T-1');
    self::assertSame('cancelled', $this->reloadRun($run)->getRunState());
  }

  /**
   * By machine: the caller's open runs end, with one trace comment per ticket.
   */
  public function testCancelOnMachineLeavesOneTraceCommentPerTicket(): void {
    $this->installComments();
    $label = $this->container->get('entity_type.manager')->getStorage('bb_term')->create([
      'vid' => 'label',
      'name' => 'keep-me',
      'workspace_id' => $this->project()->getGroup()?->getWorkspace()?->id(),
    ]);
    $label->save();
    $ticket = $this->seedAssignedTicket('working');
    $ticket->set('labels', [$label->id()])->save();
    $runs = [$this->seedRun($ticket, 'working', 'running'), $this->lapsedClaim($ticket)];
    $finished = $this->seedRun($ticket, 'working', 'done');
    [$elsewhere, $elsewhere_run] = $this->runInOtherProject();
    $this->machine->set('owner_user_id', $this->admin->id())->save();

    $cancelled = $this->interventions->cancelOnMachine('workstation', $this->admin, 'box restarted');

    self::assertSame($this->ids([...$runs, $elsewhere_run]), $this->ids($cancelled), 'Every project of the machine counts.');
    self::assertSame('done', $this->reloadRun($finished)->getRunState());
    foreach ([$ticket, $elsewhere] as $kept) {
      $stored = $this->reloadTicket($kept);
      self::assertSame($kept->getState()->getId(), $stored->getState()->getId());
      self::assertFalse($stored->isFrozen());
    }
    self::assertSame([(int) $label->id()], array_map('intval', array_column($this->reloadTicket($ticket)->get('labels')->getValue(), 'target_id')));
    self::assertSame(2, $this->commentCount());
    $comments = $this->container->get('entity_type.manager')->getStorage('bb_comment')->loadByProperties(['ticket_id' => $ticket->id()]);
    $comment = reset($comments);
    self::assertInstanceOf(BbCommentInterface::class, $comment);
    self::assertSame('comment', $comment->get('type')->value);
    self::assertSame((int) $this->admin->id(), (int) $comment->get('author')->target_id);
    $body = (string) $comment->get('body')->value;
    foreach ($runs as $run) {
      self::assertSame('cancelled', $this->reloadRun($run)->getRunState());
      self::assertStringContainsString('Run ' . $run->uuid() . ' cancelled by uid1-dummy: box restarted', $body);
    }
    self::assertSame([], $this->interventions->cancelOnMachine('workstation', $this->admin, 'stop'), 'A repeat finds nothing.');
    self::assertSame([], $this->interventions->cancelOnMachine('no-such-box', $this->admin, 'stop'));
  }

  /**
   * By machine: another owner's machine looks like an unknown one.
   */
  public function testCancelOnForeignMachineCancelsNothing(): void {
    $run = $this->seedRun($this->seedAssignedTicket('working'), 'working', 'running');
    self::assertSame([], $this->interventions->cancelOnMachine('workstation', $this->admin, 'stop'));
    self::assertSame('running', $this->reloadRun($run)->getRunState());
  }

  /**
   * By machine: a run whose ticket the owner may not edit is skipped.
   */
  public function testCancelOnMachineSkipsRunsWithoutAccess(): void {
    $this->installComments();
    Role::load('conductor_claim_base_owner')
      ->grantPermissions(['view bb_comment', 'create bb_comment', 'use text format bb_rich'])->save();
    $mine = $this->seedRun($this->seedAssignedTicket('working'), 'working', 'running');
    // The owner is in no team of the other project.
    [$ticket, $theirs] = $this->runInOtherProject();
    self::assertFalse($ticket->access('update', $this->owner));
    $this->actAs($this->owner);

    self::assertSame($this->ids([$mine]), $this->ids($this->interventions->cancelOnMachine('workstation', $this->owner, 'stop')));
    self::assertSame('cancelled', $this->reloadRun($mine)->getRunState());
    self::assertSame('running', $this->reloadRun($theirs)->getRunState());
  }

  /**
   * By machine: an account that may not comment cancels nothing.
   */
  public function testCancelOnMachineNeedsCommentAccess(): void {
    $person = $this->container->get('entity_type.manager')->getStorage('user')->create([
      'name' => 'machine-owner',
      'status' => 1,
    ]);
    assert($person instanceof UserInterface);
    $person->save();
    $this->machine->set('owner_user_id', $person->id())->save();
    $run = $this->seedRun($this->seedAssignedTicket('working'), 'working', 'running');

    $this->assertRefused(fn () => $this->interventions->cancelOnMachine('workstation', $person, 'stop'), 'You may not comment on tickets.');
    self::assertSame('running', $this->reloadRun($run)->getRunState());
    self::assertSame(0, $this->commentCount());
  }

  /**
   * Ending a ticket's open runs asks no access and spares the new conductor.
   */
  public function testEndOpenRunsAsksNoAccess(): void {
    $ticket = $this->seedAssignedTicket('working');
    $own = $this->seedRun($ticket, 'working', 'running');
    $left = $this->seedRunOn($this->otherConductor(), $ticket, 'running');
    $this->actAs(new AnonymousUserSession());

    $this->interventions->endOpenRuns($ticket, 'runner reassigned', (int) $this->conductor->id());

    self::assertSame('running', $this->reloadRun($own)->getRunState());
    self::assertSame('cancelled', $this->reloadRun($left)->getRunState());
    self::assertSame('runner reassigned', $this->reloadRun($left)->getErrorLog());
  }

  /**
   * A guest may not retry or re-dispatch.
   */
  public function testGuestMayNotRetry(): void {
    [, $run] = $this->failedRun();
    $this->otherConductor();
    $this->actAs(new AnonymousUserSession());
    self::assertFalse($this->allowed(RunInterventions::RETRY, $run));
    self::assertFalse($this->allowed(RunInterventions::REDISPATCH, $run));
  }

  /**
   * Only the ticket's newest run, and only a failed one, can be retried.
   */
  public function testOnlyTheNewestFailedRunCanBeRetried(): void {
    [$ticket, $older] = $this->failedRun();
    self::assertTrue($this->allowed(RunInterventions::RETRY, $older));
    $newer = $this->seedRun($ticket, 'working', 'failed');
    self::assertFalse($this->allowed(RunInterventions::RETRY, $older));
    self::assertTrue($this->allowed(RunInterventions::RETRY, $newer));

    $done = $this->seedRun($ticket, 'working', 'done');
    self::assertFalse($this->allowed(RunInterventions::RETRY, $done));
    self::assertFalse($this->allowed(RunInterventions::RETRY, $newer), 'A newer run exists now.');
    $this->assertRefused(fn () => $this->interventions->retry($newer, $this->admin), (string) $newer->uuid());
    self::assertNull($this->requestedAt($ticket));
  }

  /**
   * The newest run is the top row of Run history, which sorts by creation.
   */
  public function testRetryFollowsTheRunHistoryOrder(): void {
    [$ticket, $top] = $this->failedRun();
    $now = $this->container->get('datetime.time')->getRequestTime();
    $created_earlier = $this->seedRun($ticket, 'working', 'failed');
    $created_earlier->set('created', $now - 3600)->save();

    $history = $this->reloadTicket($ticket)->get('runs')->getValue();
    self::assertSame((int) $top->id(), (int) $history[0]['target_id'], 'The run history lists the newest-created run first.');
    self::assertTrue($this->allowed(RunInterventions::RETRY, $top));
    self::assertFalse($this->allowed(RunInterventions::RETRY, $created_earlier));
  }

  /**
   * Retry stamps the request and changes neither run nor conductor.
   */
  public function testRetryRequestsOneMoreClaim(): void {
    [$ticket, $run] = $this->failedRun();
    $this->interventions->retry($run, $this->admin);
    self::assertSame($this->container->get('datetime.time')->getRequestTime(), $this->requestedAt($ticket));
    self::assertSame('failed', $this->reloadRun($run)->getRunState());
    self::assertSame((int) $this->conductor->id(), $this->conductorIdOf($ticket));
  }

  /**
   * A frozen ticket, a blocked ticket and a ticket without conductor refuse.
   */
  public function testNoRetryOnFrozenBlockedOrUnassignedTicket(): void {
    [$ticket, $run] = $this->failedRun();
    $this->otherConductor();
    $this->reloadTicket($ticket)->setFrozen(TRUE)->save();
    self::assertFalse($this->allowed(RunInterventions::RETRY, $run), 'frozen');
    self::assertFalse($this->allowed(RunInterventions::REDISPATCH, $run), 'frozen');
    $this->assertRefused(fn () => $this->interventions->retry($run, $this->admin));
    $this->reloadTicket($ticket)->setFrozen(FALSE)->save();
    self::assertTrue($this->allowed(RunInterventions::RETRY, $run));

    $blocker = $this->seedAssignedTicket('working');
    $this->reloadTicket($ticket)->set('blocked_by', [$blocker->id()])->save();
    self::assertFalse($this->allowed(RunInterventions::RETRY, $run), 'blocked');
    $this->reloadTicket($ticket)->set('blocked_by', [])->save();

    $this->reloadTicket($ticket)->setConductor(NULL)->save();
    self::assertFalse($this->allowed(RunInterventions::RETRY, $run), 'no conductor');
    self::assertNull($this->requestedAt($ticket));
  }

  /**
   * Re-dispatch needs another active conductor and conductor edit access.
   */
  public function testRedispatchNeedsAnotherActiveConductorAndEditAccess(): void {
    [$ticket, $run] = $this->failedRun();
    self::assertFalse($this->allowed(RunInterventions::REDISPATCH, $run), 'No other conductor.');

    $other = $this->otherConductor();
    self::assertTrue($this->allowed(RunInterventions::REDISPATCH, $run));
    self::assertSame([(int) $other->id() => 'node-other'], $this->interventions->redispatchTargets($this->reloadTicket($ticket)));

    $this->container->get('state')->set('bb_property_access_test.denied', ['edit' => ['conductor_id']]);
    self::assertTrue($this->allowed(RunInterventions::RETRY, $run), 'Retry needs no conductor access.');
    self::assertFalse($this->allowed(RunInterventions::REDISPATCH, $run), 'No runner edit access.');
    $this->assertRefused(fn () => $this->interventions->redispatch($run, (int) $other->id(), $this->admin));
    $this->container->get('state')->delete('bb_property_access_test.denied');

    $other->set('active', FALSE)->save();
    self::assertFalse($this->allowed(RunInterventions::REDISPATCH, $run), 'The other conductor is inactive.');
    self::assertSame((int) $this->conductor->id(), $this->conductorIdOf($ticket));
  }

  /**
   * Re-dispatch moves the ticket, and only to a conductor it was offered.
   */
  public function testRedispatchMovesToAnOfferedConductorOnly(): void {
    [$ticket, $run] = $this->failedRun();
    $other = $this->otherConductor();
    $project = $this->container->get('entity_type.manager')->getStorage('bb_project')->create(['name' => 'Elsewhere']);
    $project->save();
    $foreign = $this->createConductor($this->owner, 'node-elsewhere');
    $foreign->set('project_id', $project->id())->save();
    foreach ([$foreign, $this->conductor] as $refused) {
      $this->assertRefused(fn () => $this->interventions->redispatch($run, (int) $refused->id(), $this->admin));
      self::assertSame((int) $this->conductor->id(), $this->conductorIdOf($ticket));
      self::assertNull($this->requestedAt($ticket));
    }

    $moved = $this->interventions->redispatch($run, (int) $other->id(), $this->admin);
    self::assertSame('node-other', (string) $moved->getConductor()?->label());
    self::assertSame((int) $other->id(), $this->conductorIdOf($ticket));
    self::assertNotNull($this->requestedAt($ticket));
  }

  /**
   * What a run offers follows its ticket, newer runs and the conductors.
   */
  public function testRunActionsFollowNewerRunsAndConductors(): void {
    [$ticket, $run] = $this->failedRun();
    $tags = RunInterventions::runCacheability($run)->getCacheTags();
    foreach (['bb_ticket:' . $ticket->id(), 'bb_run_list', 'bb_ticket_list', 'bb_conductor_list', 'bb_machine_list'] as $tag) {
      self::assertContains($tag, $tags);
    }
    $claimed = $this->seedRun($ticket, 'working', 'claimed');
    self::assertSame(60, RunInterventions::runCacheability($claimed)->getCacheMaxAge(), 'A claim explanation ages.');
  }

  /**
   * A conductor covers its active runs and the newest failed run per ticket.
   */
  public function testConductorCoversActiveAndNewestFailedRuns(): void {
    $running = $this->seedRun($this->seedAssignedTicket('working'), 'working', 'running');
    $claimed = $this->seedRun($this->seedAssignedTicket('plan'), 'plan', 'claimed');
    $failed = $this->seedRun($this->seedAssignedTicket('plan'), 'plan', 'failed');
    $recovered = $this->seedAssignedTicket('plan');
    $this->seedRun($recovered, 'plan', 'failed');
    $this->seedRun($recovered, 'plan', 'done');
    $closed = $this->seedAssignedTicket('plan');
    $this->seedRun($closed, 'plan', 'failed');
    $closed->getState()->applyTransitionById('cancel');
    $closed->save();
    $sibling = $this->createConductor($this->owner, 'node-sibling');
    $sibling->set('machine', $this->machine->id())->save();
    $sibling_run = $this->seedRunOn($sibling, $this->seedAssignedTicket('working'), 'running');
    $other_machine = $this->createConductor($this->owner, 'node-elsewhere');
    $other_machine->set('machine', $this->createMachine('laptop')->id())->save();
    $this->seedRunOn($other_machine, $this->seedAssignedTicket('working'), 'running');
    foreach (['running', 'failed'] as $state) {
      $frozen = $this->seedAssignedTicket('working');
      $frozen->setFrozen(TRUE);
      $frozen->save();
      $this->seedRun($frozen, 'working', $state);
    }

    self::assertSame(
      $this->ids([$running, $claimed, $failed]),
      $this->ids($this->interventions->restartCoveredRuns($this->conductor)),
    );
    self::assertSame(
      $this->ids([$running, $claimed, $failed, $sibling_run]),
      $this->ids($this->interventions->restartCoveredRuns($this->machine)),
    );
  }

  /**
   * A ticket's own set: its active runs and a newest run that failed.
   *
   * The failed run need not park the ticket or make it wait; a frozen or
   * closed ticket and a ticket whose newest run succeeded have none.
   */
  public function testTicketCoversActiveRunsAndNewestFailedRun(): void {
    $failed = $this->seedAssignedTicket('plan');
    $failed_run = $this->seedRun($failed, 'plan', 'failed');
    // Past the wait after one failure, so the ticket is claimable again.
    $this->container->get('database')->update('bb_run')
      ->fields(['changed' => $this->container->get('datetime.time')->getRequestTime() - 3600])
      ->condition('id', $failed_run->id())
      ->execute();
    $this->container->get('entity_type.manager')->getStorage('bb_run')->resetCache();
    $running = $this->seedAssignedTicket('working');
    $running_run = $this->seedRun($running, 'working', 'running');
    $recovered = $this->seedAssignedTicket('plan');
    $this->seedRun($recovered, 'plan', 'failed');
    $this->seedRun($recovered, 'plan', 'done');
    $frozen = $this->seedAssignedTicket('working');
    $this->seedRun($frozen, 'working', 'failed');
    $frozen->setFrozen(TRUE);
    $frozen->save();

    self::assertFalse($this->container->get('bb_core.failed_run_circuit_breaker')->isTripped($failed));
    self::assertSame($this->ids([$failed_run]), $this->ids($this->interventions->ticketRestartRuns($failed)));
    self::assertSame($this->ids([$running_run]), $this->ids($this->interventions->ticketRestartRuns($running)));
    self::assertSame([], $this->interventions->ticketRestartRuns($recovered));
    self::assertSame([], $this->interventions->ticketRestartRuns($frozen));
    self::assertSame(
      [(int) $failed->id() => [(int) $failed_run->id()], (int) $running->id() => [(int) $running_run->id()]],
      array_map(fn (array $runs): array => $this->ids($runs), RunInterventions::byTicket([$failed_run, $running_run])),
    );
  }

  /**
   * The owner cancels the selected runs with a note; the ticket stays.
   */
  public function testOwnerCancelsSelectedRunsWithNoteAndKeepsTicket(): void {
    $active_ticket = $this->seedAssignedTicket('working');
    $active = $this->seedRun($active_ticket, 'working', 'running');
    $parked = $this->seedAssignedTicket('plan');
    $this->seedRun($parked, 'plan', 'failed');
    $this->seedRun($parked, 'plan', 'failed');
    $last_failed = $this->seedRun($parked, 'plan', 'failed');
    $left_out = $this->seedRun($this->seedAssignedTicket('plan'), 'plan', 'claimed');
    $frozen = $this->seedAssignedTicket('working');
    $frozen->setFrozen(TRUE)->save();
    $frozen_run = $this->seedRun($frozen, 'working', 'running');
    $breaker = $this->container->get('bb_core.failed_run_circuit_breaker');
    self::assertTrue($breaker->isTripped($parked));

    $restarted = $this->interventions->cancelSelected([$active, $last_failed, $frozen_run], $this->owner, RunInterventions::restartReason($this->machine));

    self::assertSame($this->ids([$active, $last_failed, $frozen_run]), $this->ids($restarted));
    self::assertSame(0, $this->commentCount());
    foreach ([$active, $last_failed, $frozen_run] as $run) {
      $reloaded = $this->reloadRun($run);
      self::assertSame('cancelled', $reloaded->getRunState());
      self::assertStringContainsString('cancelled by claim-base-owner: Restart runs (machine workstation)', (string) $reloaded->getErrorLog());
    }
    self::assertSame('claimed', $this->reloadRun($left_out)->getRunState());
    self::assertSame('working', $this->reloadTicket($active_ticket)->getState()->getId());
    self::assertFalse($breaker->isTripped($this->reloadTicket($parked)));
    self::assertSame('Restart runs (runner node-base)', RunInterventions::restartReason($this->conductor));
    self::assertSame('Restart runs (ticket ' . $parked->getIdentifier() . ')', RunInterventions::restartReason($parked));
  }

  /**
   * One run outside every rule refuses the whole selection.
   */
  public function testOneRefusedRunCancelsNothing(): void {
    $active = $this->seedRun($this->seedAssignedTicket('working'), 'working', 'running');
    $done = $this->seedRun($this->seedAssignedTicket('working'), 'working', 'done');
    [$ticket, $older_failed] = $this->failedRun();
    $this->seedRun($ticket, 'working', 'failed');

    foreach ([$done, $older_failed] as $refused) {
      $this->assertRefused(fn () => $this->interventions->cancelSelected([$active, $refused], $this->owner, 'stop'), (string) $refused->uuid());
    }
    self::assertSame('running', $this->reloadRun($active)->getRunState());
  }

  /**
   * The reported condition: two dead running runs block their tickets.
   *
   * One machine-level restart leaves no active run, and the conductor claims
   * each ticket exactly once.
   */
  public function testMachineRestartFreesTicketsForOneFreshClaimEach(): void {
    $first = $this->seedAssignedTicket('working');
    $second = $this->seedAssignedTicket('plan');
    $this->seedRun($first, 'working', 'running');
    $this->seedRun($second, 'plan', 'running');
    self::assertNull($this->claimService->claimNext($this->conductor));

    $this->interventions->cancelSelected($this->interventions->restartCoveredRuns($this->machine), $this->owner, 'restart');

    self::assertSame([], $this->container->get('bb_core.active_runs')->openOnMachine($this->machine));
    $claimed = [];
    while ($run = $this->claimService->claimNext($this->conductor)) {
      $claimed[] = $run->getTicketId();
    }
    sort($claimed);
    self::assertSame([(int) $first->id(), (int) $second->id()], $claimed);
  }

  /**
   * Restart ends each ticket's open runs, a lapsed claim too, or none at all.
   */
  public function testRestartIsAllOrNothing(): void {
    // Owns the first ticket's machine and may edit no ticket.
    $person = $this->container->get('entity_type.manager')->getStorage('user')
      ->create(['name' => 'machine-owner', 'status' => 1]);
    assert($person instanceof UserInterface);
    $person->save();
    $this->machine->set('owner_user_id', $person->id())->save();
    $first = $this->seedAssignedTicket('working');
    $runs = [$this->seedRun($first, 'working', 'running'), $this->lapsedClaim($first)];
    $idle = $this->seedAssignedTicket('working');
    $second = $this->seedAssignedTicket('working');
    $elsewhere = $this->createConductor($this->admin, 'node-elsewhere');
    $elsewhere->set('machine', $this->createMachine('laptop', $this->admin)->id())->save();
    $foreign = $this->seedRunOn($elsewhere, $second, 'running');

    $this->assertRefused(fn () => $this->interventions->restart([$first, $second], $person, 'restart'), (string) $foreign->uuid());
    self::assertSame('running', $this->reloadRun($runs[0])->getRunState());

    $restarted = $this->interventions->restart([$first, $idle], $person, 'restart');
    self::assertSame([(int) $first->id() => $this->ids($runs)], array_map($this->ids(...), $restarted));
    foreach ($runs as $run) {
      self::assertSame('cancelled', $this->reloadRun($run)->getRunState());
    }
  }

  /**
   * Restart decides on the stored ticket: one frozen meanwhile is left out.
   */
  public function testRestartLeavesOutTicketFrozenMeanwhile(): void {
    $held = $this->seedAssignedTicket('plan');
    $run = $this->seedRun($held, 'plan', 'failed');
    $this->reloadTicket($held)->setFrozen(TRUE)->save();
    self::assertFalse($held->isFrozen(), 'The caller still holds the old ticket.');

    self::assertSame([], $this->interventions->restart([$held], $this->admin, 'restart'));
    self::assertSame('failed', $this->reloadRun($run)->getRunState());
  }

  /**
   * Whether the stored run offers the action to the current user.
   */
  private function allowed(string $action, BbRunInterface $run): bool {
    return $this->interventions->allowed($action, $this->reloadRun($run));
  }

  /**
   * Asserts that the call is refused, naming the given text.
   */
  private function assertRefused(callable $call, string $text = 'You may not'): void {
    try {
      $call();
    }
    catch (\InvalidArgumentException $e) {
      self::assertStringContainsString($text, $e->getMessage());
      return;
    }
    self::fail('The call must be refused.');
  }

  /**
   * A working ticket with its newest run failed.
   *
   * @return array{0: \Drupal\bb_core\Entity\BbTicketInterface, 1: \Drupal\bb_core\Entity\BbRunInterface}
   *   The ticket and the failed run.
   */
  private function failedRun(): array {
    $ticket = $this->seedAssignedTicket('working');
    return [$this->reloadTicket($ticket), $this->seedRun($ticket, 'working', 'failed')];
  }

  /**
   * A claim of the ticket whose lease is over.
   */
  private function lapsedClaim(BbTicketInterface $ticket): BbRunInterface {
    return $this->seedRun($ticket, 'working', 'claimed', $this->container->get('datetime.time')->getRequestTime() - 60);
  }

  /**
   * When a retry of the ticket was last requested.
   */
  private function requestedAt(BbTicketInterface $ticket): ?int {
    return $this->container->get('bb_core.ticket_retry')->requestedAt($ticket);
  }

  /**
   * The stored ticket's conductor id.
   */
  private function conductorIdOf(BbTicketInterface $ticket): int {
    return (int) $this->reloadTicket($ticket)->get('conductor_id')->target_id;
  }

  /**
   * The project of the base conductor.
   */
  private function project(): BbProjectInterface {
    $project = $this->conductor->get('project_id')->entity;
    assert($project instanceof BbProjectInterface);
    return $project;
  }

  /**
   * A run on the base machine for a project without a team.
   *
   * @return array{0: \Drupal\bb_core\Entity\BbTicketInterface, 1: \Drupal\bb_core\Entity\BbRunInterface}
   *   The ticket and its running run.
   */
  private function runInOtherProject(): array {
    $etm = $this->container->get('entity_type.manager');
    $project = $etm->getStorage('bb_project')->create([
      'name' => 'Elsewhere',
      'group_id' => $this->project()->get('group_id')->target_id,
    ]);
    $project->save();
    $conductor = $this->createConductor($this->owner, 'node-elsewhere');
    $conductor->set('project_id', $project->id())->set('machine', $this->machine->id())->save();
    $ticket = $etm->getStorage('bb_ticket')->create([
      'title' => 'Elsewhere',
      'workflow' => 'bb_work',
      'project_id' => $project->id(),
    ]);
    assert($ticket instanceof BbTicketInterface);
    $ticket->save();
    return [$ticket, $this->seedRunOn($conductor, $ticket, 'running')];
  }

  /**
   * Adds what a trace comment needs: its bundle and text format.
   */
  private function installComments(): void {
    FilterFormat::create(['format' => 'bb_rich', 'name' => 'Rich'])->save();
    $this->container->get('entity_type.manager')->getStorage('bb_comment_type')
      ->create(['id' => 'bb_comment', 'label' => 'Comment'])->save();
    $this->container->get('entity_type.bundle.info')->clearCachedBundles();
  }

  /**
   * How many comments are stored.
   */
  private function commentCount(): int {
    return (int) $this->container->get('entity_type.manager')->getStorage('bb_comment')
      ->getQuery()->accessCheck(FALSE)->count()->execute();
  }

  /**
   * Makes the account the current one.
   */
  private function actAs(AccountInterface $account): void {
    $this->container->get('current_user')->setAccount($account);
  }

  /**
   * A second conductor of the shared owner, on the same project.
   */
  private function otherConductor(): BbConductorInterface {
    return $this->createConductor($this->owner, 'node-other', ['plan', 'working', 'review']);
  }

  /**
   * Creates a machine, owned by the conductors' owner unless told otherwise.
   */
  private function createMachine(string $name, ?UserInterface $owner = NULL): BbMachineInterface {
    $machine = $this->container->get('entity_type.manager')->getStorage('bb_machine')->create([
      'name' => $name,
      'host_key' => $name,
      'owner_user_id' => ($owner ?? $this->owner)->id(),
      'max_parallel' => 5,
      'current_load' => 0,
    ]);
    assert($machine instanceof BbMachineInterface);
    $machine->save();
    return $machine;
  }

  /**
   * Seeds a run of the ticket on another conductor.
   */
  private function seedRunOn(BbConductorInterface $conductor, BbTicketInterface $ticket, string $state): BbRunInterface {
    $run = $this->seedRun($ticket, $ticket->getState()->getId(), $state);
    $run->set('conductor_id', $conductor->id())->save();
    return $run;
  }

  /**
   * The sorted ids of these runs.
   *
   * @param array<\Drupal\bb_core\Entity\BbRunInterface> $runs
   *   The runs.
   *
   * @return list<int>
   *   Their ids.
   */
  private function ids(array $runs): array {
    $ids = array_map(static fn (BbRunInterface $run): int => (int) $run->id(), array_values($runs));
    sort($ids);
    return $ids;
  }

}
