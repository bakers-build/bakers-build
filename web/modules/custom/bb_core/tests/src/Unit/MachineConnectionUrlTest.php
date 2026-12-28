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

  /**
   * The machine's own private address: SSH, port 22, its exact host, any user.
   */
  #[DataProvider('privateAddresses')]
  public function testIsPrivateAddress(string $url, string $host_key, bool $own): void {
    self::assertSame($own, MachineConnectionUrl::isPrivateAddress($url, $host_key));
  }

  /**
   * Addresses, host keys and whether the address is the machine's own.
   *
   * @return array<string, array{string, string, bool}>
   *   The cases.
   */
  public static function privateAddresses(): array {
    return [
      'own' => ['ssh://bakers@bb-box-1', 'box-1', TRUE],
      'any user' => ['ssh://coder@bb-box-1', 'box-1', TRUE],
      'no user' => ['ssh://bb-box-1', 'box-1', TRUE],
      'any case' => ['SSH://bakers@BB-Box-1/', 'bOX-1', TRUE],
      'port 22' => ['ssh://bakers@bb-box-1:22', 'box-1', TRUE],
      'other port' => ['ssh://bakers@bb-box-1:2222', 'box-1', FALSE],
      'HTTPS' => ['https://bb-box-1', 'box-1', FALSE],
      'other machine' => ['ssh://bakers@bb-box-2', 'box-1', FALSE],
      'longer name' => ['ssh://bakers@bb-box-1.example.org', 'box-1', FALSE],
      'host as user' => ['ssh://bb-box-1@host', 'box-1', FALSE],
      'invalid host key' => ['ssh://bakers@bb-box.1', 'box.1', FALSE],
    ];
  }

  /**
   * A host key that is no host label gives no name.
   */
  #[DataProvider('hostKeys')]
  public function testPrivateHost(string $host_key, ?string $host): void {
    self::assertSame($host, MachineConnectionUrl::privateHost($host_key));
  }

  /**
   * Host keys and their host on the private network.
   *
   * @return array<string, array{string, string|null}>
   *   The cases.
   */
  public static function hostKeys(): array {
    return [
      'lowercased' => ['Box-1', 'bb-box-1'],
      'UUID' => ['645ab895-b76a-5ada-8177-739c5b8ac740', 'bb-645ab895-b76a-5ada-8177-739c5b8ac740'],
      'longest' => [str_repeat('a', 59), 'bb-' . str_repeat('a', 59)],
      'too long' => [str_repeat('a', 60), NULL],
      'empty' => ['', NULL],
      'dot' => ['box.1', NULL],
      'underscore' => ['my_box', NULL],
      'space' => ['my box', NULL],
      'trailing hyphen' => ['box-', NULL],
      'trailing newline' => ["box\n", NULL],
    ];
  }

}
