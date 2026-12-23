<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\bb_core\Account\UnknownUser;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * The unknown user takes over what an account wrote and stays blocked.
 */
#[Group('bb_core')]
final class UnknownUserTest extends ClaimKernelTestBase {

  /**
   * Tickets, comments and runs name the unknown user; nothing else changes.
   */
  public function testTakesOverEveryReference(): void {
    $author = $this->user('author');
    $uid = (int) $author->id();
    $this->conductor->set('owner_user_id', $uid)->save();
    $ticket = $this->seedAssignedTicket('working');
    $ticket->set('owner_user_id', $uid)->set('assignee_user_id', $uid)->set('reviewers', [$uid])->save();
    $comment = $this->storage('bb_comment')->create([
      'bundle' => 'bb_comment',
      'ticket_id' => $ticket->id(),
      'author' => $uid,
      'body' => ['value' => 'Mine', 'format' => 'plain_text'],
      'type' => 'comment',
    ]);
    $comment->save();
    $run = $this->seedRun($ticket, 'working', 'done');
    $run->set('owner_user_id', $uid)->save();
    $this->connection()->update('bb_ticket')->fields(['changed' => 1000])->condition('id', $ticket->id())->execute();
    // Warm the caches a reader would hit.
    $this->storage('bb_ticket')->load($ticket->id());

    $this->unknown()->takeOver($uid);

    $unknown = (int) $this->unknown()->ensure()->id();
    foreach (['bb_ticket' => $ticket, 'bb_comment' => $comment, 'bb_run' => $run] as $type => $entity) {
      $stored = $this->storage($type)->load($entity->id());
      self::assertInstanceOf(ContentEntityInterface::class, $stored);
      self::assertSame('Unknown user', (string) $stored->get($type === 'bb_comment' ? 'author' : 'owner_user_id')->entity?->label(), $type);
    }
    $stored = $this->reloadTicket($ticket);
    self::assertSame($unknown, (int) $stored->get('assignee_user_id')->target_id);
    self::assertSame([$unknown], array_map('intval', array_column($stored->get('reviewers')->getValue(), 'target_id')));
    self::assertSame(1000, (int) $stored->get('changed')->value, 'the change date stays');
    self::assertSame([], $this->columnsHolding($uid));
  }

  /**
   * A ticket whose author is gone still validates and saves.
   */
  public function testTicketOfDeletedAuthorStaysEditable(): void {
    $author = $this->user('author');
    $ticket = $this->seedAssignedTicket('plan');
    $ticket->set('owner_user_id', $author->id())->save();
    $this->unknown()->takeOver((int) $author->id());
    $author->setSyncing(TRUE)->delete();

    $editor = $this->conductor->get('owner_user_id')->entity;
    self::assertInstanceOf(UserInterface::class, $editor);
    $this->container->get('current_user')->setAccount($editor);
    $stored = $this->reloadTicket($ticket)->set('title', 'Edited');
    self::assertSame([], array_map(static fn ($violation): string => (string) $violation->getMessage(), iterator_to_array($stored->validate()->getByField('owner_user_id'))));
    $stored->save();
    self::assertSame('Edited', (string) $this->reloadTicket($ticket)->label());
  }

  /**
   * One account per site, blocked, without address or role.
   */
  public function testIsOneBlockedAccount(): void {
    $unknown = $this->unknown()->ensure();
    self::assertSame($unknown->id(), $this->unknown()->ensure()->id());
    self::assertTrue($unknown->isBlocked());
    self::assertSame('', (string) $unknown->getEmail());
    self::assertSame([], $unknown->getRoles(TRUE));
  }

  /**
   * It cannot be unblocked, renamed or deleted.
   */
  public function testRefusesUnblockRenameAndDelete(): void {
    $this->unknown()->ensure();
    $changes = [
      'unblock' => static fn (UserInterface $user) => $user->activate()->save(),
      'rename' => static fn (UserInterface $user) => $user->setUsername('Somebody')->save(),
      'address' => static fn (UserInterface $user) => $user->setEmail('somebody@example.test')->save(),
      'delete' => static fn (UserInterface $user) => $user->delete(),
    ];
    foreach ($changes as $change => $apply) {
      $refused = FALSE;
      try {
        $stored = $this->storage('user')->loadUnchanged($this->unknown()->ensure()->id());
        self::assertInstanceOf(UserInterface::class, $stored);
        $apply($stored);
      }
      catch (EntityStorageException) {
        $refused = TRUE;
      }
      self::assertTrue($refused, $change);
    }
    $this->storage('user')->resetCache();
    self::assertTrue($this->unknown()->ensure()->isBlocked());
  }

  /**
   * Every user reference column of the tested types that still holds the uid.
   *
   * Lists the tables and columns the database has, not the field definitions
   * the service walks; an account column is named after its field.
   *
   * @return list<string>
   *   Columns as table.column.
   */
  private function columnsHolding(int $uid): array {
    $connection = $this->connection();
    $found = [];
    $checked = 0;
    foreach (['bb_ticket', 'bb_comment', 'bb_run', 'bb_conductor'] as $prefix) {
      foreach ($connection->schema()->findTables($prefix . '%') as $table) {
        $row = $connection->select($table, 't')->fields('t')->range(0, 1)->execute()?->fetchAssoc() ?: [];
        foreach (preg_grep('/^(author|reviewers_target_id|.*_user_id|decided_by|.*uid)$/', array_keys($row)) ?: [] as $column) {
          $checked++;
          if ($connection->select($table)->condition($column, $uid)->countQuery()->execute()?->fetchField()) {
            $found[] = "$table.$column";
          }
        }
      }
    }
    self::assertGreaterThanOrEqual(5, $checked, 'the check found the account columns');
    return $found;
  }

  /**
   * An active account.
   */
  private function user(string $name): UserInterface {
    $user = $this->storage('user')->create(['name' => $name, 'status' => 1]);
    self::assertInstanceOf(UserInterface::class, $user);
    $user->save();
    return $user;
  }

  /**
   * The service under test.
   */
  private function unknown(): UnknownUser {
    return $this->container->get(UnknownUser::class);
  }

  /**
   * The database.
   */
  private function connection(): Connection {
    return $this->container->get('database');
  }

  /**
   * An entity storage.
   */
  private function storage(string $type): EntityStorageInterface {
    return $this->container->get('entity_type.manager')->getStorage($type);
  }

}
