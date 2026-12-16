<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Access;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\Tests\bb_core\Kernel\Tool\BakersToolTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A closed ticket keeps its estimate and origin editable, nothing else.
 *
 * Both are billing and provenance data that are often filled in after the
 * work is done. Whoever may edit the ticket keeps that right for these two
 * fields; every other field stays frozen.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ClosedTicketFieldAccessTest extends BakersToolTestBase {

  /**
   * The fields a closed ticket keeps editable.
   */
  private const EDITABLE = ['time_estimate', 'origin'];

  /**
   * A sample of the fields that stay frozen.
   */
  private const FROZEN = ['title', 'description', 'priority', 'labels', 'links', 'assignee_user_id', 'state'];

  /**
   * A workspace lead edits estimate and origin of a done ticket, nothing else.
   */
  public function testLeadEditsOnlyEstimateAndOriginOnDoneTicket(): void {
    $lead = $this->member('lead-closed', 'lead');
    $ticket = $this->doneTicket('CA-1');

    foreach (self::EDITABLE as $field) {
      self::assertTrue($ticket->get($field)->access('edit', $lead), "$field stays editable.");
    }
    foreach (self::FROZEN as $field) {
      self::assertFalse($ticket->get($field)->access('edit', $lead), "$field stays frozen.");
    }
  }

  /**
   * A guest who may only view the ticket keeps no update right on it.
   *
   * As on an open ticket, the entity's update access is the gate every
   * editing surface checks before field access.
   */
  public function testGuestCannotUpdateDoneTicket(): void {
    $guest = $this->member('guest-closed', 'guest');
    $ticket = $this->doneTicket('CA-2');

    self::assertTrue($ticket->access('view', $guest));
    self::assertFalse($ticket->access('update', $guest));
  }

  /**
   * A session token outside any run scope keeps its account's ordinary right.
   *
   * The terminal wind-up grant lets any session writer reach a done ticket;
   * it must not widen into these two fields for a view-only account.
   */
  public function testSessionWriterOutOfScopeUsesItsOrdinaryRight(): void {
    $lead = $this->member('session-lead', 'lead', TRUE);
    $guest = $this->member('session-guest', 'guest', TRUE);
    $ticket = $this->doneTicket('CA-3');
    $scope = $this->container->get('bb_core.write_scope');
    self::assertFalse($scope->isTicketInScope($lead, (int) $ticket->id()));
    self::assertFalse($scope->isTicketInScope($guest, (int) $ticket->id()));

    foreach (self::EDITABLE as $field) {
      self::assertTrue($ticket->get($field)->access('edit', $lead), "A lead's session edits $field.");
      self::assertFalse($ticket->get($field)->access('edit', $guest), "A guest's session does not edit $field.");
    }
    self::assertTrue($ticket->get('cleaned_up')->access('edit', $guest), 'The cleanup flag keeps its grant.');
    self::assertFalse($ticket->get('title')->access('edit', $lead), 'title stays frozen.');
  }

  /**
   * A legacy closed row in a non-terminal state stays frozen entirely.
   *
   * Any save of it cancels the ticket, so an estimate edit would change state.
   */
  public function testLegacyClosedNonTerminalTicketStaysFrozen(): void {
    $lead = $this->member('lead-legacy', 'lead');
    $ticket = $this->ticket('CA-4', ['state' => 'working']);
    $this->container->get('database')->update('bb_ticket')
      ->fields(['closed' => 1])
      ->condition('id', $ticket->id())
      ->execute();
    $ticket = $this->reload($ticket);
    self::assertTrue($ticket->isClosed());

    foreach (self::EDITABLE as $field) {
      self::assertFalse($ticket->get($field)->access('edit', $lead), "$field stays frozen.");
    }
  }

  /**
   * A done ticket of the fixture project; its own save closes it.
   */
  private function doneTicket(string $identifier): BbTicketInterface {
    $ticket = $this->ticket($identifier, ['state' => 'done']);
    self::assertTrue($ticket->isClosed());
    return $ticket;
  }

  /**
   * An account with the given workspace rank on the fixture project's team.
   */
  private function member(string $name, string $rank, bool $session = FALSE): UserInterface {
    $roles = [];
    if ($session) {
      $etm = $this->container->get('entity_type.manager');
      if ($etm->getStorage('user_role')->load('session_agent') === NULL) {
        $etm->getStorage('user_role')->create(['id' => 'session_agent', 'label' => 'Session agent'])->save();
        Role::load('session_agent')->grantPermissions(['write bakers via session scope'])->save();
      }
      $roles[] = 'session_agent';
    }
    $account = $this->account($name, $roles);
    $this->addMembership($this->workspace, $account, [$rank]);
    $this->addMembership($this->project->get('teams')->entity, $account);
    return $account;
  }

}
