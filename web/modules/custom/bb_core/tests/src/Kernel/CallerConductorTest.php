<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Conductor\ConductorRegistrar;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Resource\ClaimNextResource;
use Drupal\bb_core\Resource\TicketClaimResource;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Which runner a caller owns, and how the claim endpoints answer without one.
 */
#[Group('bb_core')]
final class CallerConductorTest extends ClaimKernelTestBase {

  /**
   * The owner gets the runner registered under the id.
   */
  public function testOwnerGetsTheRunner(): void {
    self::assertSame($this->conductor->id(), $this->registrar()->callerConductor('node-base', $this->owner())->id());
  }

  /**
   * An unknown or empty id is not found, whether or not the caller has runners.
   */
  public function testUnknownAndEmptyIdAreNotFound(): void {
    self::assertSame(404, $this->refusal('node-unknown', $this->owner()));
    self::assertSame(404, $this->refusal('', $this->owner()));
  }

  /**
   * Another user's runner is refused, project access or not.
   */
  public function testForeignOwnerIsRefused(): void {
    $foreign = $this->account('foreign-owner');
    self::assertSame(403, $this->refusal('node-base', $foreign));
    $this->addContributorEverywhere($foreign);
    self::assertSame(403, $this->refusal('node-base', $foreign));
  }

  /**
   * An owner without access to the runner's project is refused.
   */
  public function testOwnerWithoutProjectAccessIsRefused(): void {
    $owner = $this->account('owner-without-project');
    $this->createConductor($owner, 'node-no-project');
    self::assertSame(403, $this->refusal('node-no-project', $owner));
  }

  /**
   * An inactive runner is refused only where an active one is required.
   */
  public function testInactiveRunnerIsRefusedWhenActiveIsRequired(): void {
    $this->conductor->set('active', FALSE)->save();
    self::assertSame(403, $this->refusal('node-base', $this->owner()));
    self::assertSame($this->conductor->id(), $this->registrar()->callerConductor('node-base', $this->owner(), FALSE)->id());
  }

  /**
   * Two owners holding the same id each get their own runner.
   */
  public function testSharedIdResolvesPerOwner(): void {
    $second = $this->account('second-owner');
    $this->addContributorEverywhere($second);
    $other = $this->createConductor($second, 'node-base');
    self::assertSame($this->conductor->id(), $this->registrar()->callerConductor('node-base', $this->owner())->id());
    self::assertSame($other->id(), $this->registrar()->callerConductor('node-base', $second)->id());
  }

  /**
   * Claim-next accepts the legacy alias and refuses a missing or foreign id.
   */
  public function testClaimNextResolvesTheCallersRunner(): void {
    self::assertSame(204, $this->claimNext($this->owner(), ['conductor_id' => 'node-base']));
    self::assertSame(204, $this->claimNext($this->owner(), ['machine_id' => 'node-base']));
    self::assertSame(404, $this->claimNext($this->owner(), []));
    self::assertSame(403, $this->claimNext($this->account('foreign-claimer'), ['conductor_id' => 'node-base']));

    $this->seedAssignedTicket('working', 'CALLER-1');
    $this->conductor->set('active', FALSE)->save();
    self::assertSame(204, $this->claimNext($this->owner(), ['conductor_id' => 'node-base']));
  }

  /**
   * The ticket claim refuses the same way; an inactive runner is a conflict.
   */
  public function testTicketClaimResolvesTheCallersRunner(): void {
    $ticket = $this->seedAssignedTicket('working', 'CALLER-2');
    self::assertSame(404, $this->claimTicket($ticket, $this->owner(), []));
    self::assertSame(403, $this->claimTicket($ticket, $this->account('foreign-claimer'), ['conductor_id' => 'node-base']));

    $this->conductor->set('active', FALSE)->save();
    self::assertSame(409, $this->claimTicket($ticket, $this->owner(), ['conductor_id' => 'node-base']));
    self::assertSame(409, $this->claimTicket($ticket, $this->owner(), ['machine_id' => 'node-base']));
  }

  /**
   * The HTTP status claim-next answers.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The caller.
   * @param array<string, string> $attributes
   *   The request attributes.
   */
  private function claimNext(AccountInterface $account, array $attributes): int {
    $this->container->get('current_user')->setAccount($account);
    try {
      return ClaimNextResource::create($this->container)->process($this->claimRequest($attributes))->getStatusCode();
    }
    catch (HttpException $e) {
      return $e->getStatusCode();
    }
  }

  /**
   * The HTTP status the claim of a ticket answers.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The caller.
   * @param array<string, string> $attributes
   *   The request attributes.
   */
  private function claimTicket(BbTicketInterface $ticket, AccountInterface $account, array $attributes): int {
    $this->container->get('current_user')->setAccount($account);
    try {
      return TicketClaimResource::create($this->container)
        ->process($this->claimRequest($attributes), $ticket)
        ->getStatusCode();
    }
    catch (HttpException $e) {
      return $e->getStatusCode();
    }
  }

  /**
   * A claim request carrying data.attributes.
   *
   * @param array<string, string> $attributes
   *   The attributes.
   */
  private function claimRequest(array $attributes): Request {
    return Request::create('/', 'POST', [], [], [], [],
      json_encode(['data' => ['attributes' => $attributes]], JSON_THROW_ON_ERROR));
  }

  /**
   * The HTTP status the resolver refuses with.
   */
  private function refusal(string $registrationId, AccountInterface $account): int {
    try {
      $this->registrar()->callerConductor($registrationId, $account);
    }
    catch (HttpException $e) {
      return $e->getStatusCode();
    }
    self::fail('The runner was expected to be refused.');
  }

  /**
   * The shared runner's owner.
   */
  private function owner(): UserInterface {
    $owner = $this->conductor->get('owner_user_id')->entity;
    self::assertInstanceOf(UserInterface::class, $owner);
    return $owner;
  }

  /**
   * A new account without any membership.
   */
  private function account(string $name): UserInterface {
    $account = $this->container->get('entity_type.manager')->getStorage('user')->create(['name' => $name, 'status' => 1]);
    self::assertInstanceOf(UserInterface::class, $account);
    $account->save();
    return $account;
  }

  /**
   * The registrar service.
   */
  private function registrar(): ConductorRegistrar {
    $registrar = $this->container->get('bb_core.conductor_registrar');
    self::assertInstanceOf(ConductorRegistrar::class, $registrar);
    return $registrar;
  }

}
