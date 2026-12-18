<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_addon\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;
use Drupal\bb_addon\Preview\GateToken;
use PHPUnit\Framework\Attributes\Group;

/**
 * The signed, host-bound and expiring gate token.
 */
#[Group('bb_addon')]
final class GateTokenTest extends UnitTestCase {

  private const HOST = 'bakers-1-web-abcdefgh.preview.test';

  /**
   * The clock.
   */
  private int $now = 1_000_000;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    new Settings(['hash_salt' => 'salt-one']);
  }

  /**
   * A fresh token names its user on its own host.
   */
  public function testValidTokenNamesItsUser(): void {
    self::assertSame(7, $this->tokens()->verify($this->tokens()->mint(self::HOST, 7, 120, GateToken::ENTRY), self::HOST, GateToken::ENTRY));
  }

  /**
   * Another host, an expired, tampered or foreign-key token names nobody.
   */
  public function testRefusedTokens(): void {
    $token = $this->tokens()->mint(self::HOST, 7, 120, GateToken::ENTRY);
    self::assertNull($this->tokens()->verify($token, 'other-1-web-abcdefgh.preview.test', GateToken::ENTRY), 'other host');
    [$payload, $signature] = explode('.', $token);
    $claims = ['h' => self::HOST, 'u' => 1, 'e' => $this->now + 120, 'p' => GateToken::ENTRY];
    $forged = rtrim(strtr(base64_encode((string) json_encode($claims)), '+/', '-_'), '=');
    self::assertNull($this->tokens()->verify("$forged.$signature", self::HOST, GateToken::ENTRY), 'tampered payload');
    self::assertNull($this->tokens()->verify("$payload.x$signature", self::HOST, GateToken::ENTRY), 'tampered signature');
    foreach (['', 'garbage', '..', "$payload."] as $broken) {
      self::assertNull($this->tokens()->verify($broken, self::HOST, GateToken::ENTRY), "broken '$broken'");
    }
    $this->now += 121;
    self::assertNull($this->tokens()->verify($token, self::HOST, GateToken::ENTRY), 'expired');
    $this->now -= 121;
    new Settings(['hash_salt' => 'salt-two']);
    self::assertNull($this->tokens()->verify($token, self::HOST, GateToken::ENTRY), 'other key');
  }

  /**
   * An entry token is no cookie, and a cookie is no entry token.
   */
  public function testPurposesDoNotCross(): void {
    $cookie = $this->tokens()->mint(self::HOST, 7, 28800, GateToken::COOKIE);
    self::assertSame(7, $this->tokens()->verify($cookie, self::HOST, GateToken::COOKIE));
    self::assertNull($this->tokens()->verify($cookie, self::HOST, GateToken::ENTRY), 'cookie as entry token');
    self::assertNull($this->tokens()->verify($this->tokens()->mint(self::HOST, 7, 120, GateToken::ENTRY), self::HOST, GateToken::COOKIE), 'entry token as cookie');
  }

  /**
   * The token service on the test clock.
   */
  private function tokens(): GateToken {
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturnCallback(fn (): int => $this->now);
    return new GateToken($time);
  }

}
