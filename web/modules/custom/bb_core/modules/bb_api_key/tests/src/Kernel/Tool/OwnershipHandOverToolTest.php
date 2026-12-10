<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel\Tool;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A workspace lead hands a provisioner's groups and teams to another one.
 */
#[Group('bb_api_key')]
#[RunTestsInSeparateProcesses]
final class OwnershipHandOverToolTest extends ProvisionerToolTestBase {

  /**
   * One item, then the rest; the output names what moved.
   */
  public function testLeadHandsOver(): void {
    $successor = $this->serviceAccount('krew-next', $this->foreignTeam, TRUE);
    $second = $this->team('Second crew', $this->provisioner);
    $this->setCurrentUser($this->lead);

    $one = $this->outputs($this->runTool('bakers_ownership_hand_over', [
      'from' => $this->provisioner->uuid(),
      'to' => $successor->uuid(),
      'items' => [$second->uuid()],
    ]));
    self::assertSame([$second->uuid()], $one['items']);

    $rest = $this->outputs($this->runTool('bakers_ownership_hand_over', [
      'from' => $this->provisioner->uuid(),
      'to' => $successor->uuid(),
    ]));
    self::assertSame([$this->ownTeam->uuid()], $rest['items']);
    self::assertSame([], $this->provisioner()->ownedBy($this->provisioner));
  }

  /**
   * A provisioner, a contributor and a lead naming a foreign item are refused.
   */
  public function testRefusals(): void {
    $successor = $this->serviceAccount('krew-next', $this->foreignTeam, TRUE);
    $input = ['from' => $this->provisioner->uuid(), 'to' => $successor->uuid()];
    foreach (['provisioner' => $this->provisioner, 'contributor' => $this->actor] as $case => $caller) {
      $this->setCurrentUser($caller);
      $result = $this->runTool('bakers_ownership_hand_over', $input);
      self::assertFalse($result->isSuccess(), $case);
    }
    $this->setCurrentUser($this->lead);
    $this->assertFailure(
      $this->runTool('bakers_ownership_hand_over', $input + ['items' => [$this->foreignTeam->uuid()]]),
      'not a group or team the provisioner owns',
    );
    $this->assertFailure(
      $this->runTool('bakers_ownership_hand_over', $input + ['items' => ['00000000-0000-0000-0000-000000000000']]),
      'not a group or team the provisioner owns',
    );
    self::assertSame([$this->ownTeam->uuid()], array_map(static fn ($item) => $item->uuid(), $this->provisioner()->ownedBy($this->provisioner)));
  }

}
