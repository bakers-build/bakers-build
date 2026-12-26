<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Unit;

use Drupal\bb_core\Conductor\MachineConnectionUrl;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The terminal command people copy for a machine's address.
 */
#[Group('bb_core')]
final class MachineConnectionUrlTest extends UnitTestCase {

  /**
   * Only a safe SSH address gives a command.
   */
  #[DataProvider('addresses')]
  public function testSshCommand(string $url, ?string $command): void {
    self::assertSame($command, MachineConnectionUrl::sshCommand($url));
  }

  /**
   * Addresses and their commands.
   *
   * @return array<string, array{string, string|null}>
   *   The address and the expected command.
   */
  public static function addresses(): array {
    return [
      'user' => ['ssh://bakers@bb-box-1', 'ssh bakers@bb-box-1'],
      'no user' => ['ssh://host.example', 'ssh host.example'],
      'upper-case scheme and trailing slash' => ['SSH://bakers@host/', 'ssh bakers@host'],
      'default port' => ['ssh://christian@100.64.0.10:22', 'ssh christian@100.64.0.10'],
      'other port' => ['ssh://christian@100.64.0.10:2222', 'ssh -p 2222 christian@100.64.0.10'],
      'IPv6' => ['ssh://user@[::1]:2222', 'ssh -p 2222 user@::1'],
      'IPv6 without user' => ['ssh://[fd7a::1]', 'ssh fd7a::1'],
      'encoded plain user' => ['ssh://jane%2Edoe@host', 'ssh jane.doe@host'],
      'HTTPS' => ['https://example.com/connect', NULL],
      'invalid' => ['ssh://user@host/path', NULL],
      'empty' => ['', NULL],
      'command substitution' => ['ssh://%24(id)@host', NULL],
      'raw command substitution' => ['ssh://$(id)@host', NULL],
      'separator' => ['ssh://a;id@host', NULL],
      'encoded separator' => ['ssh://a%3Bid@host', NULL],
      'option' => ['ssh://-oProxyCommand=id@host', NULL],
      'encoded option' => ['ssh://%2DG@host', NULL],
    ];
  }

}
