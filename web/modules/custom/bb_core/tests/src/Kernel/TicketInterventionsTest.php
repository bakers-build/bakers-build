<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Ticket\TicketInterventions;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Freezing and cancelling a ticket checks the acting account, then writes.
 */
#[Group('bb_core')]
final class TicketInterventionsTest extends ClaimKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = ['bb_property_access_test'];

  /**
   * A contributor of the ticket's workspace.
   */
  private UserInterface $editor;

  /**
   * An account without any membership.
   */
  private UserInterface $outsider;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $editor = $this->conductor->get('owner_user_id')->entity;
    self::assertInstanceOf(UserInterface::class, $editor);
    $this->editor = $editor;
    $outsider = $this->container->get('entity_type.manager')->getStorage('user')->create([
      'name' => 'outsider',
      'status' => 1,
    ]);
    self::assertInstanceOf(UserInterface::class, $outsider);
    $outsider->save();
    $this->outsider = $outsider;
  }

  /**
   * The passed account freezes and unfreezes, whoever is logged in.
   */
  public function testTheGivenAccountFreezes(): void {
    $this->container->get('current_user')->setAccount($this->outsider);
    $ticket = $this->seedAssignedTicket('working');
    $run = $this->seedRun($ticket, 'working', 'running');

    self::assertTrue($this->interventions()->setFrozen($ticket, TRUE, $this->editor)->isFrozen());
    self::assertTrue($this->reloadTicket($ticket)->isFrozen());
    self::assertStringEndsWith('frozen by claim-base-owner', (string) $this->reloadRun($run)->getErrorLog());
    self::assertSame((int) $this->outsider->id(), (int) $this->container->get('current_user')->id(), 'The caller is current again.');

    $frozen_at = $this->reloadTicket($ticket)->getFrozenAt();
    $this->interventions()->setFrozen($ticket, TRUE, $this->editor);
    self::assertTrue($this->reloadTicket($ticket)->isFrozen(), 'Freezing a frozen ticket succeeds.');
    self::assertSame($frozen_at, $this->reloadTicket($ticket)->getFrozenAt());

    $this->interventions()->setFrozen($ticket, FALSE, $this->editor);
    self::assertFalse($this->reloadTicket($ticket)->isFrozen());
  }

  /**
   * The passed account cancels the ticket, whoever is logged in.
   */
  public function testTheGivenAccountCancels(): void {
    $this->container->get('current_user')->setAccount($this->outsider);
    $ticket = $this->seedAssignedTicket('working');

    $cancelled = $this->interventions()->cancel($ticket, 'working', $this->editor);

    self::assertSame('cancelled', $cancelled->getState()->getId());
    self::assertSame('cancelled', $this->reloadTicket($ticket)->getState()->getId());
  }

  /**
   * An account without ticket access is refused, even while an editor is on.
   */
  public function testAnAccountWithoutAccessIsRefused(): void {
    $this->container->get('current_user')->setAccount($this->editor);
    $ticket = $this->seedAssignedTicket('working');
    $this->assertRefused($ticket, fn () => $this->interventions()->setFrozen($ticket, TRUE, $this->outsider));
    $this->assertRefused($ticket, fn () => $this->interventions()->cancel($ticket, 'working', $this->outsider));
  }

  /**
   * Update access alone is not enough: the written field decides too.
   */
  public function testDeniedFieldIsRefused(): void {
    $ticket = $this->seedAssignedTicket('working');
    $this->container->get('state')->set('bb_property_access_test.denied', ['edit' => ['frozen', 'state']]);
    $this->assertRefused($ticket, fn () => $this->interventions()->setFrozen($ticket, TRUE, $this->editor));
    $this->assertRefused($ticket, fn () => $this->interventions()->cancel($ticket, 'working', $this->editor));
  }

  /**
   * The stored state decides, not the one of the passed object.
   */
  public function testStaleStateIsRefused(): void {
    $ticket = $this->seedAssignedTicket('plan');
    $stale = clone $ticket;
    $ticket->getState()->applyTransitionById('to_working');
    $ticket->save();
    $this->assertRefused($ticket, fn () => $this->interventions()->cancel($stale, 'plan', $this->editor));
  }

  /**
   * A change that leaves the ticket invalid is refused.
   */
  public function testInvalidTicketIsRefused(): void {
    $ticket = $this->seedAssignedTicket('working');
    $ticket->set('origin', str_repeat('x', 2049))->save();
    $this->assertRefused($ticket, fn () => $this->interventions()->setFrozen($ticket, TRUE, $this->editor));
  }

  /**
   * Asserts that the change is refused and the ticket stays as it was.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket, working and not frozen.
   * @param callable(): mixed $change
   *   The change.
   */
  private function assertRefused(BbTicketInterface $ticket, callable $change): void {
    try {
      $change();
    }
    catch (\InvalidArgumentException) {
      $cached = $this->container->get('entity_type.manager')->getStorage('bb_ticket')->load($ticket->id());
      self::assertInstanceOf(BbTicketInterface::class, $cached);
      foreach ([$cached, $this->reloadTicket($ticket)] as $stored) {
        self::assertSame('working', $stored->getState()->getId());
        self::assertFalse($stored->isFrozen());
      }
      return;
    }
    self::fail('The change is refused.');
  }

  /**
   * The service under test.
   */
  private function interventions(): TicketInterventions {
    return $this->container->get('bb_core.ticket_interventions');
  }

}
