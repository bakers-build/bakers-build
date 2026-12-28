<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_core\Kernel\OgScopeFixtureTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Entity\Worklog;
use Drupal\bb_track\Entity\WorklogChange;
use Drupal\bb_track\WorklogChanges;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Changes by someone other than the author are audited per field.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class WorklogChangesTest extends KernelTestBase {

  use OgScopeFixtureTrait;
  use TeamWorldTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file',
    'image',
    'system',
    'user',
    'field',
    'options',
    'text',
    'link',
    'filter',
    'datetime',
    'entity',
    'state_machine',
    'og',
    'serialization',
    'jsonapi',
    'island',
    'bb_core',
    'bb_track',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user',
      'file',
      'og_membership',
      'bb_workspace',
      'bb_group',
      'bb_team',
      'bb_project',
      'bb_ticket',
      'bb_track_submission',
      'bb_track_account',
      'bb_track_billing_sheet',
      'bb_track_worklog',
      'bb_track_worklog_change',
    ] as $entity_type_id) {
      $this->installEntitySchema($entity_type_id);
    }
    $this->installSchema('file', ['file_usage']);
    $this->installOgScopeFixture();
    $this->createUser([], 'uid1-dummy');
    $this->createTeamWorld();
  }

  /**
   * A lead's edit writes one row per changed field with old and new values.
   */
  public function testLeadEditWritesOneRowPerChangedField(): void {
    $entry = $this->teamEntry('M', 'P1');
    $old_account = (string) $entry->get('account_id')->entity?->label();
    $this->actAs($this->createUser(['administer bakers'], 'billing-admin'));
    $support = $this->container->get('bb_track.assignments')
      ->saveAccount((int) $this->world['P1']->id(), ['name' => 'Support']);

    $this->actAs($this->world['L']);
    $this->load($entry)
      ->set('description', 'Security update')
      ->set('account_id', $support->id())
      ->save();

    $rows = $this->rows($entry);
    $fields = array_map(static fn(WorklogChange $row) => $row->get('field')->value, $rows);
    sort($fields);
    self::assertSame(['account_id', 'description'], $fields);
    $by_field = array_column(array_map(static fn(WorklogChange $row) => [
      'field' => $row->get('field')->value,
      'old' => $row->get('old_value')->value,
      'new' => $row->get('new_value')->value,
      'editor' => (int) $row->get('editor_id')->target_id,
    ], $rows), NULL, 'field');
    self::assertSame([
      'field' => 'description',
      'old' => 'M on P1',
      'new' => 'Security update',
      'editor' => (int) $this->world['L']->id(),
    ], $by_field['description']);
    self::assertSame($old_account, $by_field['account_id']['old']);
    self::assertSame('Support', $by_field['account_id']['new']);
  }

  /**
   * Moving time between two accounts with the same name is still audited.
   */
  public function testSameNamedAccountSwitchIsAudited(): void {
    $entry = $this->teamEntry('M', 'P1');
    $this->actAs($this->createUser(['administer bakers'], 'billing-admin'));
    $assignments = $this->container->get('bb_track.assignments');
    $first = $assignments->saveAccount((int) $this->world['P1']->id(), ['name' => 'Support']);
    $second = $assignments->saveAccount((int) $this->world['P1']->id(), ['name' => 'Support']);
    $this->load($entry)->set('account_id', $first->id())->save();
    $before = count($this->rows($entry));

    $this->actAs($this->world['L']);
    $this->load($entry)->set('account_id', $second->id())->save();

    $after = $this->rows($entry);
    $rows = array_slice($after, 0, count($after) - $before);
    self::assertCount(1, $rows);
    self::assertSame('account_id', $rows[0]->get('field')->value);
  }

  /**
   * Date and duration are stored as display text.
   */
  public function testDateAndDurationAreDisplayText(): void {
    $entry = $this->teamEntry('M', 'P1');
    $this->actAs($this->world['L']);
    $this->load($entry)->set('work_date', '2026-12-09')->set('duration_seconds', 5400)->save();
    $values = [];
    foreach ($this->rows($entry) as $row) {
      $values[$row->get('field')->value] = [$row->get('old_value')->value, $row->get('new_value')->value];
    }
    self::assertSame(['2026-12-08', '2026-12-09'], $values['work_date']);
    self::assertSame(['1:00', '1:30'], $values['duration_seconds']);
  }

  /**
   * The author's own edit adds no audit entry.
   */
  public function testOwnerEditWritesNothing(): void {
    $entry = $this->teamEntry('M', 'P1');
    $this->actAs($this->world['M']);
    $this->load($entry)->set('description', 'Own fix')->save();
    self::assertSame([], $this->rows($entry));
  }

  /**
   * A save that changes nothing tracked writes nothing.
   */
  public function testUnchangedSaveWritesNothing(): void {
    $entry = $this->teamEntry('M', 'P1');
    $this->actAs($this->world['L']);
    $this->load($entry)->save();
    self::assertSame([], $this->rows($entry));
  }

  /**
   * A lead's switch to non-billable is audited; a sheet change is not.
   */
  public function testOnlyTheNonBillableSwitchIsAudited(): void {
    $entry = $this->teamEntry('M', 'P1');
    $this->actAs($this->world['L']);
    $this->load($entry)->setNonBillable(TRUE)->save();
    $rows = $this->rows($entry);
    self::assertCount(1, $rows);
    self::assertSame(['billing_status', 'No', 'Yes'], [
      $rows[0]->get('field')->value,
      $rows[0]->get('old_value')->value,
      $rows[0]->get('new_value')->value,
    ]);
    $this->load($entry)->setNonBillable(FALSE)->save();
    self::assertCount(2, $this->rows($entry));
    $account = $entry->get('account_id')->entity;
    assert($account instanceof Account);
    $date = (string) $entry->get('work_date')->value;
    $this->container->get('bb_track.billing_sheets')->create($account, $date, $date, [$entry->uuid()], NULL);
    self::assertSame('draft', $this->load($entry)->get('billing_status')->value);
    self::assertCount(2, $this->rows($entry));
  }

  /**
   * A write without a user is recorded with editor 0.
   */
  public function testSystemWriteIsRecordedWithoutEditor(): void {
    $entry = $this->teamEntry('M', 'P1');
    $this->actAs(new AnonymousUserSession());
    $this->load($entry)->set('description', 'Script fix')->save();
    $rows = $this->rows($entry);
    self::assertCount(1, $rows);
    self::assertSame(0, (int) $rows[0]->get('editor_id')->target_id);
  }

  /**
   * Change rows are readable where the worklog is, and never writable.
   */
  public function testChangeRowsVisibleToAuthorAndLeadOnly(): void {
    $entry = $this->teamEntry('M', 'P1');
    $this->actAs($this->world['L']);
    $this->load($entry)->set('description', 'Lead fix')->save();
    [$row] = $this->rows($entry);
    self::assertTrue($row->access('view', $this->world['M']));
    self::assertTrue($row->access('view', $this->world['L']));
    self::assertFalse($row->access('view', $this->world['M2']));
    self::assertFalse($row->access('view', $this->world['WL']));
    self::assertFalse($row->access('update', $this->world['L']));
    self::assertFalse($row->access('delete', $this->world['M']));
  }

  /**
   * Deleting a worklog removes its change rows.
   */
  public function testHardDeleteRemovesChangeRows(): void {
    $entry = $this->teamEntry('M', 'P1');
    $this->actAs($this->world['L']);
    $this->load($entry)->set('description', 'Lead fix')->save();
    self::assertCount(1, $this->rows($entry));
    $this->actAs($this->world['M']);
    $this->load($entry)->delete();
    $left = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog_change')
      ->getQuery()->accessCheck(FALSE)->count()->execute();
    self::assertSame(0, (int) $left);
  }

  /**
   * Storage refuses a project move by anyone but the owner or the system.
   */
  public function testOnlyOwnerMovesProjectInStorage(): void {
    $entry = $this->teamEntry('M', 'P1');
    $this->actAs($this->world['L']);
    try {
      $this->load($entry)->set('project_id', $this->world['P2']->id())->save();
      self::fail('A lead moved the entry to another project.');
    }
    catch (\DomainException $error) {
      self::assertSame('Only the owner may move an entry to another project.', $error->getMessage());
    }
    self::assertSame((int) $this->world['P1']->id(), (int) $this->load($entry)->get('project_id')->target_id);
    self::assertSame([], $this->rows($entry));
  }

  /**
   * Makes the account the current user.
   */
  private function actAs(AccountInterface $account): void {
    $this->container->get('current_user')->setAccount($account);
  }

  /**
   * Loads the stored entry fresh.
   */
  private function load(Worklog $entry): Worklog {
    $loaded = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->loadUnchanged($entry->id());
    self::assertInstanceOf(Worklog::class, $loaded);
    return $loaded;
  }

  /**
   * The entry's change rows, newest first.
   *
   * @return list<\Drupal\bb_track\Entity\WorklogChange>
   *   Rows.
   */
  private function rows(Worklog $entry): array {
    $changes = $this->container->get('bb_track.worklog_changes');
    self::assertInstanceOf(WorklogChanges::class, $changes);
    return $changes->forWorklog($this->load($entry));
  }

}
