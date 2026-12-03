<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\bb_core\Deployment\DeploymentLookup;
use Drupal\Tests\bb_core\Kernel\Tool\BakersToolTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Deployment presentation respects project, access and completion boundaries.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class DeploymentLookupTest extends BakersToolTestBase {

  /**
   * A shipment counts only accessible project work and names its targets.
   */
  public function testShipmentCountsAndEnvironments(): void {
    $this->installEntitySchema('bb_environment');
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_environment');
    $develop = $storage->create(['name' => 'develop', 'project_id' => $this->project->id()]);
    $develop->save();
    $production = $storage->create(['name' => 'production', 'project_id' => $this->project->id()]);
    $production->save();
    $foreign = $this->project->createDuplicate();
    $foreign->save();
    $type = $this->term('type', 'ship')->id();
    $first = $this->ticket('LOOK-1');
    $second = $this->ticket('LOOK-2');
    $other = $this->ticket('OTHER-1', ['project_id' => $foreign->id()]);
    $older = $this->ticket('LOOK-D1', [
      'ticket_type' => $type,
      'created' => 100,
      'referenced_tickets' => [$first->id(), $second->id(), $other->id()],
      'environments' => [$develop->id(), $production->id()],
    ]);
    $newer = $this->ticket('LOOK-D2', [
      'ticket_type' => $type,
      'created' => 200,
      'referenced_tickets' => [$first->id(), $older->id()],
      'environments' => [$develop->id()],
    ]);
    $lookup = $this->container->get('bb_core.deployment_lookup');
    self::assertSame([1, 2], [$lookup->carriedCount($newer), $lookup->carriedCount($older)]);
    self::assertSame(
      [['develop'], ['develop', 'production']],
      [$lookup->environmentLabels($newer), $lookup->environmentLabels($older)],
    );
  }

  /**
   * A viewer without read access receives neither rows nor badges.
   */
  public function testUnreadableDeploymentHidden(): void {
    $ticket = $this->ticket('LOOK-1');
    $deployment = $this->ticket('LOOK-D1', [
      'ticket_type' => $this->term('type', 'ship')->id(),
      'referenced_tickets' => [$ticket->id()],
      'closed' => TRUE,
    ]);
    $this->container->get('current_user')->setAccount($this->account('outsider'));
    $lookup = $this->container->get('bb_core.deployment_lookup');
    self::assertSame(0, $lookup->carriedCount($deployment));
    self::assertSame([], $lookup->deployedEnvironments($ticket));
  }

  /**
   * Open deployments contribute no badge; closed environments are distinct.
   */
  public function testBadgesOnlyFromClosedAndDeduplicated(): void {
    $this->installEntitySchema('bb_environment');
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_environment');
    $develop = $storage->create(['name' => 'develop', 'project_id' => $this->project->id()]);
    $develop->save();
    $production = $storage->create(['name' => 'production', 'project_id' => $this->project->id()]);
    $production->save();
    $ticket = $this->ticket('LOOK-1');
    $values = [
      'ticket_type' => $this->term('type', 'ship')->id(),
      'referenced_tickets' => [$ticket->id()],
      'environments' => [$develop->id()],
    ];
    $this->ticket('LOOK-OPEN', $values);
    $lookup = $this->container->get('bb_core.deployment_lookup');
    self::assertInstanceOf(DeploymentLookup::class, $lookup);
    self::assertSame([], $lookup->deployedEnvironments($ticket));
    $this->ticket('LOOK-C1', ['closed' => TRUE, 'created' => 100] + $values);
    $this->ticket('LOOK-C2', ['closed' => TRUE, 'created' => 200] + $values);
    $foreign = $this->project->createDuplicate();
    $foreign->save();
    $this->ticket('OTHER-C3', [
      'closed' => TRUE,
      'created' => 300,
      'project_id' => $foreign->id(),
      'environments' => [$production->id()],
    ] + $values);
    self::assertSame(['develop', 'production'], $lookup->deployedEnvironments($ticket));
    self::assertSame([(int) $ticket->id() => ['develop', 'production']], $lookup->deployedEnvironmentsMultiple([$ticket]));
  }

  /**
   * A deployment without a target is listed but contributes no badge.
   */
  public function testDeploymentWithoutEnvironment(): void {
    $this->installEntitySchema('bb_environment');
    $ticket = $this->ticket('LOOK-1');
    $deployment = $this->ticket('LOOK-D1', [
      'ticket_type' => $this->term('type', 'ship')->id(),
      'referenced_tickets' => [$ticket->id()],
      'closed' => TRUE,
    ]);
    $lookup = $this->container->get('bb_core.deployment_lookup');
    self::assertSame([], $lookup->environmentLabels($deployment));
    self::assertSame([], $lookup->deployedEnvironments($ticket));
  }

}
