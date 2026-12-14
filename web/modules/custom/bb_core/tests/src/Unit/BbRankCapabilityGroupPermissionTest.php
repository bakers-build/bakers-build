<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Unit;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\bb_core\Access\BbRankCapability;
use Drupal\bb_core\Access\MembershipResolutionGuard;
use Drupal\og\OgAccessInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * A request asks OG about one group permission of one account once.
 *
 * Rendering a page asks the same question for every link and row; OG resolves
 * the membership each time. A membership change forgets the account's answers.
 */
#[Group('bb_core')]
final class BbRankCapabilityGroupPermissionTest extends UnitTestCase {

  /**
   * The same question is answered from memory; a different one is asked.
   */
  public function testTheSameQuestionReachesOgOnce(): void {
    $og = $this->createMock(OgAccessInterface::class);
    $og->expects(self::exactly(4))->method('userAccess')
      ->willReturnCallback(static fn (EntityInterface $group, string $permission): AccessResult => AccessResult::allowedIf($permission === 'view'));
    $capability = new BbRankCapability(
      NULL,
      $og,
      $this->createMock(EntityTypeManagerInterface::class),
      $this->createMock(LoggerInterface::class),
      new MembershipResolutionGuard(),
      NULL,
      FALSE,
    );
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(7);
    $north = $this->group('42');
    $south = $this->group('43');

    self::assertTrue($capability->hasGroupPermission($account, 'view', $north));
    self::assertTrue($capability->hasGroupPermission($account, 'view', $north));
    self::assertFalse($capability->hasGroupPermission($account, 'edit', $north));
    self::assertTrue($capability->hasGroupPermission($account, 'view', $south));

    // A membership change resets the account's answers; OG is asked again.
    $capability->reset(7);
    self::assertTrue($capability->hasGroupPermission($account, 'view', $north));
  }

  /**
   * A group entity with an ID.
   */
  private function group(string $id): EntityInterface {
    $group = $this->createMock(EntityInterface::class);
    $group->method('getEntityTypeId')->willReturn('bb_workspace');
    $group->method('id')->willReturn($id);
    return $group;
  }

}
