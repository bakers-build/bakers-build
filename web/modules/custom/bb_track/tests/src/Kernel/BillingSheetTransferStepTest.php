<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_core\Kernel\Workspace\WorkspaceTransferFixtureTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A workspace transfer moves billing sheets with their numbers.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class BillingSheetTransferStepTest extends KernelTestBase {

  use WorkspaceTransferFixtureTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'field', 'filter', 'og', 'bb_core', 'datetime', 'views', 'serialization', 'jsonapi', 'bb_track',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installTransferFixture(['bb_track_account', 'bb_track_billing_sheet']);
  }

  /**
   * Billing sheets keep their numbers; a number the target has is named.
   */
  public function testSheetsMoveWithTheirNumbers(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $sheet = $this->make('bb_track_billing_sheet', [
      'workspace_id' => $source->id(),
      'number' => 'BS-2026-0001',
      'sequence' => 1,
    ]);
    $this->make('bb_track_billing_sheet', [
      'workspace_id' => $target->id(),
      'number' => 'BS-2026-0001',
      'sequence' => 1,
    ]);

    $this->assertStringContainsString('BS-2026-0001', implode(' ', $this->transfer()->preview($source, $target, $this->owner)->warnings()));
    $this->transfer()->transfer($source, $target, $this->owner);

    $this->assertSame((int) $target->id(), $this->workspaceOf($sheet));
    $this->assertSame('BS-2026-0001', (string) $this->reload('bb_track_billing_sheet', $sheet->id())->get('number')->value);
  }

}
