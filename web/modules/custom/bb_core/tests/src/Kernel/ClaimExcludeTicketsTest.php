<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Resource\ClaimNextResource;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A conductor holds tickets whose dispatch cannot heal by itself.
 */
#[Group('bb_core')]
final class ClaimExcludeTicketsTest extends ClaimKernelTestBase {

  /**
   * An excluded ticket gets no run; the others are still claimed.
   */
  public function testExcludedTicketIsNotClaimed(): void {
    $held = $this->seedAssignedTicket('working', 'HELD-1');
    $other = $this->seedAssignedTicket('working', 'OTHER-1');

    $run = $this->claimService->claimNextResult($this->conductor, NULL, [(string) $held->uuid()])->run;
    $this->assertNotNull($run);
    $this->assertSame((int) $other->id(), (int) $run->get('ticket_id')->target_id);

    $run->setRunState('done')->save();
    $this->assertNull($this->claimService->claimNextResult($this->conductor, NULL, [
      (string) $held->uuid(),
      (string) $other->uuid(),
    ])->run);
    $runs = $this->container->get('entity_type.manager')->getStorage('bb_run')
      ->getQuery()->accessCheck(FALSE)->condition('ticket_id', $held->id())->execute();
    $this->assertSame([], $runs, 'A held ticket gets no run.');
  }

  /**
   * The resource passes exclude_tickets through and refuses anything else.
   */
  public function testResourceReadsAndValidatesExcludeTickets(): void {
    $held = $this->seedAssignedTicket('working', 'HELD-2');
    $owner = $this->conductor->get('owner_user_id')->entity;
    $this->assertInstanceOf(AccountInterface::class, $owner);
    $resource = new ClaimNextResource($this->container->get('entity_type.manager'), $owner, $this->claimService, $this->container->get('bb_core.conductor_registrar'));
    $request = static fn (mixed $exclude): Request => Request::create('/jsonapi/bakers/claim-next', 'POST', [], [], [], [],
      json_encode(['data' => ['attributes' => ['conductor_id' => 'node-base', 'exclude_tickets' => $exclude]]], JSON_THROW_ON_ERROR));

    $this->assertSame(204, $resource->process($request([(string) $held->uuid()]))->getStatusCode());

    foreach (['not-a-list', ['not-a-uuid'], [42]] as $invalid) {
      try {
        $resource->process($request($invalid));
        $this->fail('An invalid exclude_tickets must be refused.');
      }
      catch (UnprocessableEntityHttpException $e) {
        $this->assertStringContainsString('exclude_tickets', $e->getMessage());
      }
    }
  }

}
