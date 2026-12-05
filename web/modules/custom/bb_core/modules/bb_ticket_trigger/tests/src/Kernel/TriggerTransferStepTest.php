<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_ticket_trigger\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_core\Kernel\Workspace\WorkspaceTransferFixtureTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A workspace transfer moves ticket triggers.
 */
#[Group('bb_ticket_trigger')]
#[RunTestsInSeparateProcesses]
final class TriggerTransferStepTest extends KernelTestBase {

  use WorkspaceTransferFixtureTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'field', 'filter', 'og', 'bb_core', 'views', 'serialization', 'consumers', 'simple_oauth', 'plugin', 'bb_api_key', 'bb_ticket_trigger',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installTransferFixture(['bb_ticket_trigger']);
  }

  /**
   * Ticket triggers move with their workspace.
   */
  public function testTriggersMove(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $trigger = $this->make('bb_ticket_trigger', [
      'bundle' => 'template',
      'workspace_id' => $source->id(),
      'enabled' => FALSE,
    ]);

    $this->assertSame(1, $this->transfer()->preview($source, $target, $this->owner)->counts()['Ticket triggers'] ?? 0);
    $this->transfer()->transfer($source, $target, $this->owner);

    $this->assertSame((int) $target->id(), $this->workspaceOf($trigger));
  }

}
