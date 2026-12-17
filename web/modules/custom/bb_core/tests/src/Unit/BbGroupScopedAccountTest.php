<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Unit;

use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\bb_core\Access\BbGroupScopedAccount;
use Drupal\bb_core\Access\BbRankCapabilityInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * The scoped account narrows permissions only; roles stay the real account's.
 *
 * @see \Drupal\bb_core\Access\BbGroupScopedAccount
 */
#[Group('bb_core')]
final class BbGroupScopedAccountTest extends UnitTestCase {

  /**
   * A held and a missing role are both answered by the wrapped account.
   */
  public function testHasRoleIsTheWrappedAccountsAnswer(): void {
    $account = $this->createMock(AccountInterface::class);
    $account->method('hasRole')->willReturnMap([['operator', TRUE], ['auditor', FALSE]]);
    $scoped = new BbGroupScopedAccount($account, [], $this->createMock(BbRankCapabilityInterface::class));

    self::assertTrue($scoped->hasRole('operator'));
    self::assertFalse($scoped->hasRole('auditor'));
  }

}
