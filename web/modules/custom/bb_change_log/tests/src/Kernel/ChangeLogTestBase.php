<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_change_log\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Tests\bb_core\Kernel\Tool\BakersToolTestBase;
use Drupal\Tests\bb_core\Kernel\Tool\ForeignWorkspaceTrait;
use Drupal\bb_change_log\ChangeLog;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\user\Entity\Role;

/**
 * A project with an actor who reads it, and helpers to write to it.
 */
abstract class ChangeLogTestBase extends BakersToolTestBase {

  use ForeignWorkspaceTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = ['bb_change_log'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('bb_change_log', ['bb_change_log']);
    Role::load('skill_user')->grantPermissions(['view bb_run'])->save();
  }

  /**
   * The log under test.
   */
  protected function log(): ChangeLog {
    return $this->container->get(ChangeLog::class);
  }

  /**
   * A saved comment on the ticket.
   */
  protected function comment(BbTicketInterface $ticket, string $bundle = 'bb_comment'): ContentEntityInterface {
    return $this->entity('bb_comment', [
      'bundle' => $bundle,
      'ticket_id' => $ticket->id(),
      'author' => $this->actor->id(),
      'body' => ['value' => 'text', 'format' => 'bb_rich'],
      'type' => 'comment',
    ]);
  }

  /**
   * A private review of the actor, who reviews and decides on the ticket.
   */
  protected function review(BbTicketInterface $ticket): ContentEntityInterface {
    $ticket->set('reviewers', [$this->actor->id()])->set('assignee_user_id', $this->actor->id())->save();
    return $this->comment($ticket, 'review');
  }

  /**
   * A finished run of the ticket or, with a thread, of the thread.
   */
  protected function runOf(?BbTicketInterface $ticket, ?ContentEntityInterface $thread = NULL): ContentEntityInterface {
    return $this->entity('bb_run', [
      'type' => $thread === NULL ? 'ticket' : 'thread',
      $thread === NULL ? 'ticket_id' : 'thread_id' => $thread === NULL ? $ticket?->id() : $thread->id(),
      'state' => 'done',
      'state_at_start' => 'plan',
    ]);
  }

  /**
   * A thread of the project, optionally about a ticket.
   */
  protected function thread(?BbTicketInterface $ticket = NULL): ContentEntityInterface {
    return $this->entity('bb_thread', [
      'title' => 'thread',
      'project_id' => $this->project->id(),
      'ticket_id' => $ticket?->id(),
      'owner_user_id' => $this->actor->id(),
    ]);
  }

  /**
   * A second project the actor's team works on, or that nobody reads.
   */
  protected function otherProject(bool $readable): ContentEntityInterface {
    $team = $readable
      ? $this->project->get('teams')->target_id
      : $this->entity('bb_team', ['name' => 'others', 'owner_user_id' => 1])->id();
    return $this->entity('bb_project', [
      'name' => $readable ? 'second' : 'hidden',
      'group_id' => $this->project->get('group_id')->target_id,
      'teams' => [$team],
      'owner_user_id' => 1,
    ]);
  }

  /**
   * Empties the table, so a test sees only what it writes itself.
   */
  protected function forget(): void {
    $this->container->get('database')->delete('bb_change_log')->execute();
  }

  /**
   * The stored rows as "type:id operation project", oldest first, once each.
   *
   * @return list<string>
   *   The rows.
   */
  protected function rows(): array {
    $rows = [];
    foreach ($this->container->get('database')->select('bb_change_log', 'l')->fields('l')->orderBy('id')->execute() as $row) {
      $rows[] = "$row->entity_type:$row->entity_id $row->operation $row->project_id";
    }
    return array_values(array_unique($rows));
  }

  /**
   * The changes since a number as "type operation" by UUID.
   *
   * @param array{changes: list<array{type: string, uuid: string, operation: string}>} $answer
   *   An answer of the log.
   *
   * @return array<string, string>
   *   Type and operation keyed by UUID.
   */
  protected static function byUuid(array $answer): array {
    $found = [];
    foreach ($answer['changes'] as $change) {
      self::assertArrayNotHasKey($change['uuid'], $found, 'One line per entity.');
      $found[$change['uuid']] = $change['type'] . ' ' . $change['operation'];
    }
    return $found;
  }

}
