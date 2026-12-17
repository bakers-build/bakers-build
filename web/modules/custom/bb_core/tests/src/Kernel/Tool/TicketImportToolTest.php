<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\tool\FormattedToolResultInterface;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A workspace lead imports tickets with their original times, state and number.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TicketImportToolTest extends BakersToolTestBase {

  use ForeignWorkspaceTrait;

  private const CREATED = '2020-01-02T03:04:05+00:00';

  private const CHANGED = '2021-06-07T08:09:10+02:00';

  /**
   * The importing workspace lead.
   */
  private UserInterface $lead;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    Role::load('skill_user')->grantPermissions(['create bb_ticket'])->save();
    $this->project->set('key', 'K')->save();
    $this->lead = $this->account('lead', ['skill_user']);
    $this->addMembership($this->workspace, $this->lead, ['lead']);
    $this->addMembership($this->project->get('teams')->entity, $this->lead);
    $this->container->get('current_user')->setAccount($this->lead);
  }

  /**
   * Imports with defaults for the required inputs.
   *
   * @param array<string, mixed> $values
   *   Inputs overriding the defaults.
   */
  private function import(array $values = []): FormattedToolResultInterface {
    return $this->runTool('bakers_ticket_import', $values + [
      'title' => 'Imported',
      'workflow' => 'bb_work',
      'project' => $this->project->uuid(),
      'origin' => 'https://issues.example.com/browse/ABC-1',
      'created' => self::CREATED,
    ]);
  }

  /**
   * The stored ticket of a successful import.
   *
   * @param array<string, mixed> $values
   *   Inputs overriding the defaults.
   */
  private function imported(array $values = []): BbTicketInterface {
    return $this->stored($this->outputs($this->import($values))['id']);
  }

  /**
   * The stored ticket of this UUID.
   */
  private function stored(string $uuid): BbTicketInterface {
    $ticket = $this->container->get('entity.repository')->loadEntityByUuid('bb_ticket', $uuid);
    self::assertInstanceOf(BbTicketInterface::class, $ticket);
    return $this->reload($ticket);
  }

  /**
   * The number of stored tickets.
   */
  private function ticketCount(): int {
    return (int) $this->container->get('entity_type.manager')->getStorage('bb_ticket')->getQuery()->accessCheck(FALSE)->count()->execute();
  }

  /**
   * AC1: times, a non-initial state, the origin and the number are kept.
   */
  public function testLeadImportsWithTimesStateAndNumber(): void {
    $out = $this->outputs($this->import(['number' => 1945, 'state' => 'working', 'changed' => self::CHANGED]));
    $ticket = $this->stored($out['id']);
    self::assertSame('K-1945', $ticket->getIdentifier());
    self::assertSame('K-1945', $out['identifier']);
    self::assertSame(1945, $out['number']);
    self::assertSame(strtotime(self::CREATED), (int) $ticket->get('created')->value);
    self::assertSame(strtotime(self::CHANGED), (int) $ticket->get('changed')->value);
    self::assertSame('working', $ticket->get('state')->value);
    self::assertSame('https://issues.example.com/browse/ABC-1', $ticket->get('origin')->value);
    self::assertSame((int) $this->lead->id(), (int) $ticket->get('imported_by')->target_id);
    self::assertSame(\Drupal::time()->getRequestTime(), (int) $ticket->get('imported_at')->value);
    self::assertSame((int) $this->lead->id(), (int) $ticket->get('owner_user_id')->target_id);
    self::assertSame(date('c', strtotime(self::CREATED)), $out['created']);
    self::assertSame([], $out['ignored_references']);
  }

  /**
   * AC2: everyone but a lead of the project's workspace is refused.
   */
  #[DataProvider('providerNonLeads')]
  public function testNonLeadsAreRefused(string $who): void {
    $account = $this->account($who, ['skill_user']);
    $this->addMembership($this->project->get('teams')->entity, $account);
    // A service account can only be a guest or contributor.
    $role = ['contributor' => 'contributor', 'guest' => 'guest', 'service' => 'guest', 'foreign-lead' => 'contributor'][$who];
    $this->addMembership($this->workspace, $account, [$role]);
    if ($who === 'foreign-lead') {
      $this->addMembership($this->entity('bb_workspace', ['name' => 'other', 'slug' => 'other']), $account, ['lead']);
    }
    $this->container->get('current_user')->setAccount($account);
    $before = $this->ticketCount();
    $this->assertFailure($this->import(), 'Only a lead of workspace');
    self::assertSame($before, $this->ticketCount());
  }

  /**
   * The non-lead callers.
   *
   * @return array<string, array{string}>
   *   One caller per row.
   */
  public static function providerNonLeads(): array {
    return [
      'contributor' => ['contributor'],
      'guest' => ['guest'],
      'service account' => ['service'],
      'lead of another workspace' => ['foreign-lead'],
    ];
  }

  /**
   * AC3: invalid times, origin or state create nothing; boundaries pass.
   *
   * @param array<string, mixed> $values
   *   Inputs overriding the defaults.
   * @param string|null $message
   *   Part of the failure message, NULL for a valid import.
   */
  #[DataProvider('providerInvalidImport')]
  public function testInvalidImport(array $values, ?string $message): void {
    $now = date('c', \Drupal::time()->getRequestTime());
    $values = array_map(static fn ($value) => $value === 'NOW' ? $now : $value, $values);
    $before = $this->ticketCount();
    $result = $this->runTool('bakers_ticket_import', array_filter($values + [
      'title' => 'Imported',
      'workflow' => 'bb_work',
      'project' => $this->project->uuid(),
      'origin' => 'https://issues.example.com/browse/ABC-1',
      'created' => self::CREATED,
    ], static fn ($value) => $value !== NULL));
    if ($message === NULL) {
      $this->outputs($result);
      self::assertSame($before + 1, $this->ticketCount());
      return;
    }
    $this->assertFailure($result, $message);
    self::assertSame($before, $this->ticketCount());
  }

  /**
   * Invalid and boundary inputs.
   *
   * @return array<string, array{array<string, mixed>, string|null}>
   *   Inputs and the expected failure text, NULL for success.
   */
  public static function providerInvalidImport(): array {
    return [
      'future created' => [['created' => '2999-01-01T00:00:00+00:00'], 'created'],
      'changed before created' => [['changed' => '2019-01-01T00:00:00+00:00'], 'changed'],
      'future changed' => [['changed' => '2999-01-01T00:00:00+00:00'], 'changed'],
      'missing origin' => [['origin' => NULL], 'origin'],
      'empty origin' => [['origin' => ''], 'origin'],
      'non-http origin' => [['origin' => 'ftp://example.com/1'], 'Origin must be'],
      'unparsable created' => [['created' => 'yesterday'], 'created'],
      'created without offset' => [['created' => '2020-01-02T03:04:05'], 'created'],
      'unknown state' => [['state' => 'nope'], 'state'],
      'changed equals created' => [['changed' => self::CREATED], NULL],
      'created now' => [['created' => 'NOW'], NULL],
      'milliseconds in UTC' => [['created' => '2020-01-02T03:04:05.123Z'], NULL],
      'milliseconds with offset' => [['created' => '2020-01-02T03:04:05.000+0100'], NULL],
      'overflowing month with milliseconds' => [['created' => '2020-13-02T03:04:05.123Z'], 'created'],
    ];
  }

  /**
   * AC4: a taken number names the ticket holding it and creates nothing.
   */
  public function testTakenNumberNamesTicket(): void {
    $this->imported(['number' => 17]);
    $before = $this->ticketCount();
    $this->assertFailure($this->import(['number' => 17]), 'K-17');
    self::assertSame($before, $this->ticketCount());
  }

  /**
   * AC4: running the same numbered import twice yields each ticket once.
   */
  public function testSecondRunCreatesOnlyMissing(): void {
    $this->imported(['number' => 17]);
    foreach ([17, 18] as $number) {
      $this->import(['number' => $number]);
    }
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_ticket');
    foreach (['K-17', 'K-18'] as $identifier) {
      self::assertCount(1, $storage->loadByProperties(['identifier' => $identifier]));
    }
  }

  /**
   * AC5: without a number the next free number is used.
   */
  public function testWithoutNumberGetsNextFree(): void {
    $this->imported(['number' => 7]);
    self::assertSame('K-8', $this->imported()->getIdentifier());
  }

  /**
   * AC7: an assignee is set, but no runner and no run.
   */
  public function testImportStartsNoRun(): void {
    $ticket = $this->imported(['assignee' => $this->actor->uuid(), 'state' => 'working']);
    self::assertSame((int) $this->actor->id(), (int) $ticket->get('assignee_user_id')->target_id);
    self::assertTrue($ticket->get('conductor_id')->isEmpty());
    self::assertSame(0, (int) $this->container->get('entity_type.manager')->getStorage('bb_run')->getQuery()->accessCheck(FALSE)->count()->execute());
  }

  /**
   * AC8: an author outside the workspace stays text; the importer owns it.
   */
  public function testNonMemberAuthorKeptAsText(): void {
    $this->account('outsider');
    foreach (['outsider', 'Jane Former <jane@old.example.com>'] as $author) {
      $ticket = $this->imported(['author' => $author]);
      self::assertSame((int) $this->lead->id(), (int) $ticket->get('owner_user_id')->target_id);
      self::assertSame($author, $ticket->get('imported_author')->value);
    }
  }

  /**
   * AC8: a member author, by username or e-mail, owns the ticket.
   */
  public function testMemberAuthorOwns(): void {
    $this->actor->setEmail('actor@example.com')->save();
    foreach (['actor', 'actor@example.com'] as $author) {
      $ticket = $this->imported(['author' => $author]);
      self::assertSame((int) $this->actor->id(), (int) $ticket->get('owner_user_id')->target_id);
      self::assertTrue($ticket->get('imported_author')->isEmpty());
    }
  }

  /**
   * AC9: references in any state link; unresolvable ones are listed, not fatal.
   */
  public function testReferencesAnyStateAndIgnoredListed(): void {
    $this->imported(['number' => 5, 'state' => 'done']);
    $this->imported(['number' => 6]);
    $other = $this->entity('bb_project', [
      'name' => 'other-project',
      'key' => 'OT',
      'group_id' => $this->project->get('group_id')->target_id,
      'teams' => [$this->project->get('teams')->target_id],
    ]);
    $elsewhere = $this->ticket('OT-1', ['project_id' => $other->id()])->getIdentifier();
    $out = $this->outputs($this->import(['parent' => 'K-6', 'blocked_by' => ['K-5', 'NOPE-1', $elsewhere]]));
    $ticket = $this->stored($out['id']);
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_ticket');
    $id = static fn (string $identifier) => (int) array_key_first($storage->loadByProperties(['identifier' => $identifier]));
    self::assertSame($id('K-6'), (int) $ticket->get('parent_id')->target_id);
    self::assertSame([$id('K-5')], array_map('intval', $ticket->getBlockedByIds()));
    self::assertSame(['NOPE-1', $elsewhere], $out['ignored_references']);
  }

  /**
   * AC10: an update keeps the imported created time and moves changed.
   */
  public function testImportedTimesSurviveUpdate(): void {
    $ticket = $this->imported(['changed' => self::CHANGED]);
    $this->outputs($this->runTool('bakers_ticket_update', ['ticket' => $ticket->uuid(), 'title' => 'Renamed']));
    $stored = $this->reload($ticket);
    self::assertSame(strtotime(self::CREATED), (int) $stored->get('created')->value);
    self::assertGreaterThan(strtotime(self::CHANGED), (int) $stored->get('changed')->value);
  }

  /**
   * A ticket imported done is closed at its changed time and cleaned up.
   */
  public function testImportIntoDone(): void {
    $ticket = $this->imported(['state' => 'done', 'changed' => self::CHANGED]);
    self::assertTrue($ticket->isClosed());
    self::assertSame(strtotime(self::CHANGED), $ticket->getClosedDate());
    self::assertTrue($ticket->isCleanedUp());
  }

  /**
   * Numbers below 1 are refused; a number used in another project is free.
   */
  public function testNumberBounds(): void {
    foreach ([0, -1] as $number) {
      $before = $this->ticketCount();
      $this->assertFailure($this->import(['number' => $number]), 'number');
      self::assertSame($before, $this->ticketCount());
    }
    $other = $this->entity('bb_project', [
      'name' => 'other-project',
      'key' => 'OT',
      'group_id' => $this->project->get('group_id')->target_id,
      'teams' => [$this->project->get('teams')->target_id],
    ]);
    $this->ticket('OT-3', ['project_id' => $other->id(), 'number' => 3]);
    self::assertSame('K-3', $this->imported(['number' => 3])->getIdentifier());
  }

}
