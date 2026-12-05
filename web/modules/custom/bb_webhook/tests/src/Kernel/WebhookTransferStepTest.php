<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_webhook\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_core\Kernel\Workspace\WorkspaceTransferFixtureTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A workspace transfer moves webhooks, disabling workspace-wide ones.
 */
#[Group('bb_webhook')]
#[RunTestsInSeparateProcesses]
final class WebhookTransferStepTest extends KernelTestBase {

  use WorkspaceTransferFixtureTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'field', 'filter', 'og', 'bb_core', 'views', 'serialization', 'consumers', 'simple_oauth', 'bb_api_key', 'bb_activity', 'bb_webhook',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installTransferFixture(['bb_webhook']);
  }

  /**
   * Webhooks move; a workspace-wide one arrives disabled and is named.
   */
  public function testWorkspaceWideWebhookMovesDisabled(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $group = $this->make('bb_group', ['name' => 'Clients', 'workspace_id' => $source->id()]);
    $wide = $this->make('bb_webhook', [
      'name' => 'Everything',
      'url' => 'https://example.com/a',
      'workspace_id' => $source->id(),
    ]);
    $scoped = $this->make('bb_webhook', [
      'name' => 'Clients only',
      'url' => 'https://example.com/b',
      'workspace_id' => $source->id(),
      'group_id' => $group->id(),
    ]);

    $this->assertStringContainsString('Everything', implode(' ', $this->transfer()->preview($source, $target, $this->owner)->warnings()));
    $this->transfer()->transfer($source, $target, $this->owner);

    $this->assertSame((int) $target->id(), $this->workspaceOf($wide));
    $this->assertSame((int) $target->id(), $this->workspaceOf($scoped));
    $this->assertFalse((bool) $this->reload('bb_webhook', $wide->id())->get('enabled')->value);
    $this->assertTrue((bool) $this->reload('bb_webhook', $scoped->id())->get('enabled')->value);
  }

}
