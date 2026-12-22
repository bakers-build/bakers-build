<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Ticket;

use Drupal\bb_core\Ticket\TicketInputException;
use Drupal\bb_core\Ticket\TicketWriter;
use Drupal\Tests\bb_core\Kernel\Tool\BakersToolTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The writer alone decides who imports a ticket and with which values.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TicketWriterImportTest extends BakersToolTestBase {

  private const CREATED = '2020-01-02T03:04:05+00:00';

  /**
   * A lead of the project's workspace; `actor` is a contributor.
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
  }

  /**
   * The service under test.
   */
  private function writer(): TicketWriter {
    return $this->container->get('bb_core.ticket_writer');
  }

  /**
   * The inputs of a valid import, some of them replaced.
   *
   * @param array<string, mixed> $values
   *   Inputs overriding the defaults.
   *
   * @return array<string, mixed>
   *   The inputs.
   */
  private function inputs(array $values = []): array {
    return $values + [
      'title' => 'Imported',
      'workflow' => 'bb_work',
      'project' => 'K',
      'origin' => 'https://issues.test/1',
      'created' => self::CREATED,
    ];
  }

  /**
   * Asserts that the import is refused with this text and saves nothing.
   *
   * @param array<string, mixed> $values
   *   The inputs.
   * @param \Drupal\user\UserInterface $as
   *   The importer.
   * @param string $message
   *   Part of the refusal.
   */
  private function assertRefused(array $values, UserInterface $as, string $message): void {
    $before = $this->ticketCount();
    try {
      $this->writer()->import($values, $as);
    }
    catch (TicketInputException $e) {
      self::assertStringContainsString($message, $e->getMessage());
      self::assertSame($before, $this->ticketCount());
      return;
    }
    self::fail("The import is refused: $message");
  }

  /**
   * The number of stored tickets.
   */
  private function ticketCount(): int {
    return (int) $this->container->get('entity_type.manager')->getStorage('bb_ticket')->getQuery()->accessCheck(FALSE)->count()->execute();
  }

  /**
   * The given account decides, whoever is logged in.
   */
  public function testOnlyTheGivenLeadImports(): void {
    $this->container->get('current_user')->setAccount($this->lead);
    $this->assertRefused($this->inputs(), $this->actor, 'Only a lead of workspace tool-workspace may import tickets.');

    $this->container->get('current_user')->setAccount($this->actor);
    $imported = $this->writer()->import($this->inputs(['number' => 17, 'state' => 'working', 'blocked_by' => ['NOPE-1']]), $this->lead);
    $ticket = $this->reload($imported['ticket']);
    self::assertSame(['NOPE-1'], $imported['ignored_references']);
    self::assertSame('K-17', $ticket->getIdentifier());
    self::assertSame('working', $ticket->get('state')->value);
    self::assertSame(strtotime(self::CREATED), (int) $ticket->get('created')->value);
    self::assertSame((int) $this->lead->id(), (int) $ticket->get('imported_by')->target_id);
    self::assertSame((int) $this->lead->id(), (int) $ticket->get('owner_user_id')->target_id);
  }

  /**
   * Each invalid input is refused with its own text.
   *
   * @param array<string, mixed> $values
   *   Inputs overriding the defaults.
   * @param string $message
   *   Part of the refusal.
   */
  #[DataProvider('providerInvalid')]
  public function testInvalidInputSavesNothing(array $values, string $message): void {
    $this->assertRefused($this->inputs($values), $this->lead, $message);
  }

  /**
   * Invalid inputs.
   *
   * @return array<string, array{array<string, mixed>, string}>
   *   Inputs and the refusal.
   */
  public static function providerInvalid(): array {
    return [
      'no created' => [['created' => NULL], 'created must be an ISO 8601 date-time'],
      'future created' => [['created' => '2999-01-01T00:00:00+00:00'], 'created must not be in the future.'],
      'changed before created' => [['changed' => '2019-01-01T00:00:00+00:00'], 'changed must not be before created.'],
      'no origin' => [['origin' => NULL], 'origin is required'],
      'origin of another scheme' => [['origin' => 'ftp://example.com/1'], 'Origin must be a full http or https URL'],
      'unknown state' => [['state' => 'nope'], 'state nope is not a state of workflow bb_work.'],
      'number below 1' => [['number' => 0], 'number must be 1 or more.'],
    ];
  }

  /**
   * A taken number names the ticket holding it.
   */
  public function testTakenNumberIsRefused(): void {
    $this->writer()->import($this->inputs(['number' => 17]), $this->lead);
    $this->assertRefused($this->inputs(['number' => 17]), $this->lead, 'number 17 is taken in project K by K-17');
  }

  /**
   * Raw field values reach neither a created nor an imported ticket.
   */
  public function testRawFieldValuesHaveNoEffect(): void {
    $raw = ['import' => ['state' => 'done', 'number' => 99, 'imported_by' => $this->actor->id(), 'imported_at' => 1]];
    $created = $this->reload($this->writer()->create($this->inputs($raw), $this->actor));
    self::assertSame('qualification', $created->get('state')->value);
    self::assertNotSame(99, (int) $created->get('number')->value);
    self::assertTrue($created->get('imported_at')->isEmpty());

    $imported = $this->reload($this->writer()->import($this->inputs($raw), $this->lead)['ticket']);
    self::assertSame('qualification', $imported->get('state')->value);
    self::assertSame((int) $this->lead->id(), (int) $imported->get('imported_by')->target_id);
  }

}
