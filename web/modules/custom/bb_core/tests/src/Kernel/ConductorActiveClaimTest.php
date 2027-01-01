<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\bb_core\Claim\ClaimConflictException;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachineInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests claim behavior across active-flag changes.
 */
#[Group('bb_core')]
final class ConductorActiveClaimTest extends ClaimKernelTestBase {

  /**
   * An inactive conductor receives no waiting work.
   */
  public function testInactiveConductorClaimsNothing(): void {
    $this->seedAssignedTicket();
    $this->conductor->set('active', FALSE)->save();

    self::assertNull($this->claimService->claimNextResult($this->conductor)->run);
  }

  /**
   * The direct claim endpoint is guarded too, not only claim-next (F11).
   *
   * `TicketClaimResource` (route `bb_core.ticket_claim`) reaches `claim()`
   * without ever calling `claimNextResult()`, so the guard has to be in
   * `assertEligible()` as well or an inactive conductor could still be
   * handed a run through that door.
   */
  public function testDirectClaimOfInactiveConductorIsRejected(): void {
    $ticket = $this->seedAssignedTicket();
    $this->conductor->set('active', FALSE)->save();

    $this->expectException(ClaimConflictException::class);
    $this->claimService->claim($ticket, $this->conductor);
  }

  /**
   * Re-activation permits new claims.
   */
  public function testReactivatedConductorClaimsAgain(): void {
    $this->conductor->set('active', FALSE)->save();
    $this->conductor->set('active', TRUE)->save();
    $this->seedAssignedTicket();

    self::assertNotNull($this->claimService->claimNextResult($this->conductor)->run);
  }

  /**
   * No runner of a disabled machine gets work, later ones included.
   */
  public function testRunnerOfDisabledMachineClaimsNothing(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_conductor');
    $machine = $this->disabledMachine();
    $ticket = $this->seedAssignedTicket();
    $this->conductor->set('machine', $machine->id())->save();
    $runner = $storage->loadUnchanged($this->conductor->id());
    self::assertInstanceOf(BbConductorInterface::class, $runner);

    self::assertTrue($runner->isPublished(), 'The runner itself is enabled.');
    self::assertFalse($runner->isActive());
    self::assertNull($this->claimService->claimNextResult($runner)->run);
    try {
      $this->claimService->claim($ticket, $runner);
      self::fail('The direct claim went through.');
    }
    catch (ClaimConflictException $refusal) {
      self::assertStringContainsString('inactive', $refusal->getMessage());
    }

    $machine->setPublished()->save();
    $runner = $storage->loadUnchanged($runner->id());
    self::assertInstanceOf(BbConductorInterface::class, $runner);
    self::assertNotNull($this->claimService->claimNextResult($runner)->run);
  }

  /**
   * A disabled machine of the conductor's owner.
   */
  private function disabledMachine(): BbMachineInterface {
    $machine = $this->container->get('entity_type.manager')->getStorage('bb_machine')->create([
      'name' => 'off box',
      'host_key' => 'off-box',
      'owner_user_id' => $this->conductor->get('owner_user_id')->target_id,
    ]);
    self::assertInstanceOf(BbMachineInterface::class, $machine);
    self::assertTrue($machine->isPublished(), 'A new machine is enabled.');
    $machine->setUnpublished()->save();
    return $machine;
  }

}
