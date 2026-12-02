<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel\Tool;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Tests\bb_track\Kernel\LegacyWorklogFixture;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Entity\Submission;
use Drupal\bb_track\Entity\Worklog;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Personal evidence never mixes another employee's time or records proposals.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class WorklogListToolTest extends TimeToolTestBase {

  /**
   * Reads page through own recorded/proposed time without mutating it.
   */
  public function testPersonalPagination(): void {
    $input = $this->container->get('bb_track.activity_input');
    $own = $input->input($this->activity('own'));
    $submission = Submission::create(['state' => 'proposed']);
    $submission->save();
    $proposal = $input->input($this->activity('proposal') + ['submission_id' => (int) $submission->id()]);
    $this->container->get('current_user')->setAccount($this->peer);
    $foreign = $input->input($this->activity('peer'));
    $this->addMembership($this->project->get('teams')->entity, $this->employee, ['lead']);
    $this->container->get('current_user')->setAccount($this->employee);
    self::assertTrue($foreign->access('view', $this->employee));
    $selection = ['from' => '2026-08-03', 'to' => '2026-08-09', 'limit' => 1];
    $first = $this->outputs($this->runTool('bakers_worklog_list', $selection));
    self::assertSame([$own->uuid()], array_column($first['data'], 'id'));
    self::assertSame($this->project->uuid(), $first['data'][0]['project_id']);
    self::assertSame($own->version(), $first['data'][0]['version']);
    $account = $this->container->get('entity_type.manager')->getStorage('bb_track_account')->load($this->accountId);
    self::assertSame($account->uuid(), $first['data'][0]['account']);
    self::assertSame([['id' => $this->project->uuid(), 'name' => 'Work']], $first['projects']);
    self::assertFalse($first['omitted']);
    self::assertSame(1, $first['next_offset']);
    $second = $this->outputs($this->runTool('bakers_worklog_list', $selection + ['offset' => 1]));
    self::assertSame([$proposal->uuid()], array_column($second['data'], 'id'));
    self::assertSame('proposed', $second['data'][0]['state']);
    self::assertSame($submission->uuid(), $second['data'][0]['submission_id']);
    self::assertSame(7200, $second['data'][0]['duration_seconds']);
    self::assertCount(1, $second['data'][0]['source_keys']);
    self::assertNull($second['next_offset'] ?? NULL);
    self::assertSame('proposed', Submission::load($submission->id())->get('state')->value);
  }

  /**
   * An account the caller cannot read is null and sets omitted.
   */
  public function testUnreadableAccountIsOmitted(): void {
    $owner = $this->createUser(['record own worklog'], 'viewless');
    self::assertInstanceOf(UserInterface::class, $owner);
    $this->addMembership($this->fixtureWorkspace(), $owner, ['contributor']);
    $this->container->get('current_user')->setAccount($owner);
    // Stored directly: the owner may not read the project or its account.
    $own = Worklog::create([
      'owner_user_id' => $owner->id(),
      'state' => 'recorded',
      'work_date' => '2026-08-03',
      'duration_seconds' => 600,
      'description' => 'Hidden context',
      'project_id' => $this->project->id(),
    ]);
    $own->save();
    self::assertFalse($this->project->access('view', $owner));
    $data = $this->outputs($this->runTool('bakers_worklog_list', ['from' => '2026-08-03', 'to' => '2026-08-09']));
    self::assertSame([$own->uuid()], array_column($data['data'], 'id'));
    self::assertNull($data['data'][0]['account']);
    self::assertTrue($data['omitted']);
  }

  /**
   * Invalid selection and anonymous reads cannot yield an apparent empty day.
   */
  public function testInvalidAndAnonymousReads(): void {
    foreach ([
      ['from' => '2026-02-30', 'to' => '2026-03-01'],
      ['from' => '2026-08-09', 'to' => '2026-08-03'],
      ['from' => '2025-01-01', 'to' => '2026-01-14'],
      ['from' => '2026-08-03', 'to' => '2026-08-09', 'owner' => $this->peer->uuid()],
      ['from' => '2026-08-03', 'to' => '2026-08-09', 'offset' => -1],
      ['from' => '2026-08-03', 'to' => '2026-08-09', 'limit' => 51],
    ] as $selection) {
      self::assertFalse($this->runTool('bakers_worklog_list', $selection)->isSuccess(), var_export($selection, TRUE));
    }
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    self::assertFalse($this->runTool('bakers_worklog_list', ['from' => '2026-08-03', 'to' => '2026-08-09'])->isSuccess());
  }

  /**
   * The billing status narrows to recorded and approved time with it.
   */
  public function testFiltersByBillingStatus(): void {
    $this->installEntitySchema('bb_track_billing_sheet');
    $open = $this->row($this->employee, '2026-08-04');
    $draft = $this->row($this->employee, '2026-08-05');
    $this->row($this->employee, '2026-08-06', 'proposed');
    $sheets = $this->container->get('bb_track.billing_sheets');
    $account = $this->container->get('entity_type.manager')->getStorage('bb_track_account')->load($this->accountId);
    assert($account instanceof Account);
    $sheets->create($account, '2026-08-05', '2026-08-05', [$draft->uuid()], NULL);
    $range = ['from' => '2026-08-03', 'to' => '2026-08-09'];
    $listed = fn(string $status): array => $this->outputs($this->runTool('bakers_worklog_list', $range + ['billing_status' => $status]))['data'];
    self::assertSame([$open->uuid()], array_column($listed('open'), 'id'));
    self::assertSame(['open'], array_column($listed('open'), 'billing_status'));
    self::assertSame([$draft->uuid()], array_column($listed('draft'), 'id'));
    self::assertSame([], $listed('billed'));
    self::assertCount(3, $this->outputs($this->runTool('bakers_worklog_list', $range))['data']);
  }

  /**
   * A billing status outside open, draft and billed is refused.
   */
  public function testUnknownBillingStatusIsRefused(): void {
    foreach (['paid', 'Open', 'all'] as $status) {
      $input = ['from' => '2026-08-03', 'to' => '2026-08-09', 'billing_status' => $status];
      $this->assertFailure($this->runTool('bakers_worklog_list', $input), 'Billing status is open, draft or billed.');
    }
  }

  /**
   * A contributor's filtered list holds only their own time.
   */
  public function testContributorSeesOwnRowsOnly(): void {
    $this->row($this->employee, '2026-08-04');
    $own = $this->row($this->peer, '2026-08-04');
    $this->container->get('current_user')->setAccount($this->peer);
    $input = ['from' => '2026-08-03', 'to' => '2026-08-09', 'billing_status' => 'open'];
    $data = $this->outputs($this->runTool('bakers_worklog_list', $input))['data'];
    self::assertSame([$own->uuid()], array_column($data, 'id'));
  }

  /**
   * Saves an hour of the owner on the fixture account.
   */
  private function row(UserInterface $owner, string $date, string $state = 'recorded'): Worklog {
    $entry = Worklog::create([
      'owner_user_id' => $owner->id(),
      'work_date' => $date,
      'timezone' => 'UTC',
      'duration_seconds' => 3600,
      'description' => 'Work',
      'state' => $state,
      'project_id' => $this->project->id(),
      'account_id' => $this->accountId,
    ]);
    assert($entry instanceof Worklog);
    LegacyWorklogFixture::save($entry);
    return $entry;
  }

}
