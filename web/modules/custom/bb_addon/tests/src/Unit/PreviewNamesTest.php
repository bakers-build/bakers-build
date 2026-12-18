<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_addon\Unit;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;
use Drupal\bb_addon\Preview\PreviewNames;
use PHPUnit\Framework\Attributes\Group;

/**
 * The preview host names the server assigns.
 */
#[Group('bb_addon')]
final class PreviewNamesTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    new Settings(['hash_salt' => 'salt-one']);
  }

  /**
   * A name is `<ticket>-<key>-<8 chars>`, stable, and bound to all inputs.
   */
  public function testNameIsStableAndBoundToEveryInput(): void {
    $label = $this->names()->label('BAKERS-598', 'conductor-a', 'ticket-a', 'web_app');
    self::assertMatchesRegularExpression('/^bakers-598-web-app-[a-z2-7]{8}$/', $label);
    self::assertSame($label, $this->names()->label('BAKERS-598', 'conductor-a', 'ticket-a', 'web_app'));
    self::assertNotSame($label, $this->names()->label('BAKERS-598', 'conductor-b', 'ticket-a', 'web_app'));
    self::assertNotSame($label, $this->names()->label('BAKERS-598', 'conductor-a', 'ticket-b', 'web_app'));
    self::assertNotSame($label, $this->names()->label('BAKERS-598', 'conductor-a', 'ticket-a', 'docs'));
    new Settings(['hash_salt' => 'salt-two']);
    self::assertNotSame($label, $this->names()->label('BAKERS-598', 'conductor-a', 'ticket-a', 'web_app'));
  }

  /**
   * A DNS label holds 63 bytes at most.
   */
  public function testOverlongLabelThrows(): void {
    $this->expectException(\LengthException::class);
    $this->names()->label('BAKERS-598', 'c', 't', str_repeat('k', 45));
  }

  /**
   * The names service, without storage.
   */
  private function names(): PreviewNames {
    return new PreviewNames($this->createMock(EntityTypeManagerInterface::class));
  }

}
