<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Ticket;

use Drupal\bb_core\Ticket\TicketInputException;
use Drupal\bb_core\Ticket\TicketWriter;
use Drupal\Tests\bb_core\Kernel\Tool\BakersToolTestBase;
use Drupal\Tests\bb_core\Kernel\Tool\ForeignWorkspaceTrait;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The ticket writer changes tickets as the given user, or not at all.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TicketWriterTest extends BakersToolTestBase {

  use ForeignWorkspaceTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_environment');
    Role::load('skill_user')->grantPermissions(['create bb_ticket'])->save();
  }

  /**
   * The service under test.
   */
  private function writer(): TicketWriter {
    return $this->container->get('bb_core.ticket_writer');
  }

  /**
   * The values of a valid new ticket.
   *
   * @param array<string, mixed> $values
   *   Extra or replacing values.
   *
   * @return array<string, mixed>
   *   Input for create().
   */
  private function values(array $values = []): array {
    return $values + ['title' => 'New', 'workflow' => 'bb_work', 'project' => $this->project->uuid()];
  }

  /**
   * Asserts a refusal that saved no ticket, change or term.
   */
  private function assertRefused(callable $write, string $message): void {
    $before = $this->stored();
    try {
      $write();
      self::fail('The write is refused.');
    }
    catch (TicketInputException $e) {
      self::assertStringContainsString($message, $e->getMessage());
    }
    self::assertSame($before, $this->stored());
  }

  /**
   * Every stored ticket and term.
   *
   * @return array<string, array<int|string, array<string, mixed>>>
   *   Field values keyed by entity type and id.
   */
  private function stored(): array {
    $stored = [];
    foreach (['bb_ticket', 'bb_term'] as $type) {
      // No cache reset: a caller must not find the refused values either.
      $entities = $this->container->get('entity_type.manager')->getStorage($type)->loadMultiple();
      $stored[$type] = array_map(static fn ($entity): array => array_diff_key($entity->toArray(), ['deployments' => 0]), $entities);
    }
    return $stored;
  }

  /**
   * The given user's rights decide, not those of the user logged in.
   */
  public function testWritesAsTheGivenUser(): void {
    $ticket = $this->ticket('Before');
    [, $stranger] = $this->foreignWorkspace();
    $updated = $this->writer()->update($ticket->getIdentifier(), ['title' => 'After', 'labels_remove' => ['none']], $this->actor);
    self::assertSame('After', $updated->getTitle());
    $created = $this->writer()->create($this->values(['parent' => $ticket->getIdentifier()]), $this->actor);
    self::assertSame((int) $this->actor->id(), (int) $created->get('owner_user_id')->target_id);
    self::assertSame((int) $ticket->id(), (int) $created->get('parent_id')->target_id);
    self::assertSame((int) $stranger->id(), (int) $this->container->get('current_user')->id(), 'The caller is current again.');

    $this->container->get('current_user')->setAccount($this->actor);
    $this->assertRefused(fn () => $this->writer()->update($ticket->getIdentifier(), ['title' => 'Taken'], $stranger), 'does not exist or is not readable');
    $this->assertRefused(fn () => $this->writer()->create($this->values(), $stranger), 'is not one of yours');
    self::assertSame((int) $this->actor->id(), (int) $this->container->get('current_user')->id(), 'Also after a refusal.');
  }

  /**
   * A refused update saves nothing, not even a label it made on the way.
   *
   * @param array<string, mixed> $changes
   *   The refused changes.
   * @param string $message
   *   Part of the refusal.
   */
  #[DataProvider('providerRefusedChanges')]
  public function testRefusedUpdateSavesNothing(array $changes, string $message): void {
    Role::load('skill_user')->grantPermissions(['create terms in label'])->save();
    $ticket = $this->ticket('Kept');
    $this->assertRefused(fn () => $this->writer()->update($ticket->getIdentifier(), $changes, $this->actor), $message);
  }

  /**
   * A refusal keeps the entity cache all requests share.
   */
  public function testRefusalKeepsTheSharedEntityCache(): void {
    $ticket = $this->ticket('Kept');
    $cache = $this->container->get('cache.entity');
    $cache->set('other', 'cached');
    $this->assertRefused(fn () => $this->writer()->update($ticket->getIdentifier(), [], $this->actor), 'Give a title');
    self::assertSame('cached', $cache->get('other')->data ?? NULL);
  }

  /**
   * Refused changes, each after a valid one where one is possible.
   *
   * @return array<string, array{array<string, mixed>, string}>
   *   Changes and part of the refusal.
   */
  public static function providerRefusedChanges(): array {
    $label = ['labels_add' => ['brand-new']];
    return [
      'nothing given' => [['title' => NULL], 'Give a title'],
      'title too long' => [$label + ['title' => str_repeat('x', 300)], 'title'],
      'origin' => [$label + ['origin' => 'ftp://nowhere'], 'Origin must be'],
      'description too long' => [$label + ['description' => str_repeat('x', 6145)], 'limit 6144'],
      'unknown blocker' => [$label + ['blocked_by_add' => ['NOPE-1']], 'Ticket NOPE-1 does not exist'],
      'label added and removed' => [['labels_add' => ['a'], 'labels_remove' => ['a']], 'both added and removed'],
    ];
  }

  /**
   * A refused create saves neither the ticket nor a term it made on the way.
   *
   * @param array<string, mixed> $values
   *   The refused values.
   * @param string $message
   *   Part of the refusal.
   */
  #[DataProvider('providerRefusedValues')]
  public function testRefusedCreateSavesNothing(array $values, string $message): void {
    Role::load('skill_user')->grantPermissions(['create terms in recipe'])->save();
    $this->assertRefused(fn () => $this->writer()->create($this->values($values + ['recipe' => 'brand-new']), $this->actor), $message);
  }

  /**
   * Refused values of a new ticket.
   *
   * @return array<string, array{array<string, mixed>, string}>
   *   Values and part of the refusal.
   */
  public static function providerRefusedValues(): array {
    return [
      'title too long' => [['title' => str_repeat('x', 300)], 'title'],
      'unknown blocker' => [['blocked_by' => ['NOPE-1']], 'Ticket NOPE-1 does not exist'],
      'unknown project' => [['project' => 'NOPE'], 'Project NOPE does not exist'],
      'priority' => [['priority' => 9], 'Priority must be'],
    ];
  }

}
