<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Workspace;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\File\FileSystemInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Plugin\UiPatterns\Source\BbRunOverlaySource;
use Drupal\file\FileInterface;
use Drupal\ui_patterns\SourcePluginBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Run logs follow their runs into the target workspace.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class RunLogTransferTest extends KernelTestBase {

  use WorkspaceTransferFixtureTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'field', 'filter', 'og', 'island', 'ui_patterns', 'bb_core',
  ];

  /**
   * {@inheritdoc}
   *
   * The private stream wrapper is only registered when the path is set at
   * container build time, as in core's FileTestBase.
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('stream_wrapper.private', 'Drupal\Core\StreamWrapper\PrivateStream')
      ->addTag('stream_wrapper', ['scheme' => 'private']);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    $this->installTransferFixture();
    $this->installSchema('file', ['file_usage']);
  }

  /**
   * A failed run with an error log in a project of the workspace.
   */
  private function failedRun(BbWorkspaceInterface $workspace, string $log): BbRunInterface {
    $group = $this->make('bb_group', ['name' => 'Clients ' . $workspace->id(), 'workspace_id' => $workspace->id()]);
    $project = $this->make('bb_project', ['name' => 'Shop ' . $workspace->id(), 'group_id' => $group->id()]);
    $ticket = $this->make('bb_ticket', ['title' => 'T', 'workflow' => 'bb_work', 'project_id' => $project->id()]);
    $run = $this->make('bb_run', ['ticket_id' => $ticket->id()]);
    self::assertInstanceOf(BbRunInterface::class, $run);
    $run->setErrorLog($log)->save();
    return $run;
  }

  /**
   * The run's error log file, read fresh.
   */
  private function errorLogFile(BbRunInterface $run): FileInterface {
    $run = $this->reload('bb_run', $run->id());
    $file = $run->get('error_log_file')->entity;
    self::assertInstanceOf(FileInterface::class, $file);
    return $file;
  }

  /**
   * Logs of moved runs are readable afterwards; the old files are gone.
   */
  public function testMovedRunLogsStayReadable(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $run = $this->failedRun($source, 'Error: boom');
    $old = (string) $this->errorLogFile($run)->getFileUri();
    $this->assertStringContainsString((string) $source->uuid(), $old);

    $this->transfer()->transfer($source, $target, $this->owner);

    $this->container->get('entity_type.manager')->getStorage('file')->resetCache();
    $uri = (string) $this->errorLogFile($run)->getFileUri();
    $this->assertStringContainsString('/' . $target->uuid() . '/' . $run->uuid() . '/', $uri);
    $this->assertFileDoesNotExist($old);
    $reloaded = $this->reload('bb_run', $run->id());
    self::assertInstanceOf(BbRunInterface::class, $reloaded);
    $this->assertSame('Error: boom', $reloaded->readErrorLog());
  }

  /**
   * A log written after the transfer lands in the target's directory.
   */
  public function testLateLogLandsInTarget(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $run = $this->failedRun($source, 'Error: early');

    $this->transfer()->transfer($source, $target, $this->owner);

    $run = $this->reload('bb_run', $run->id());
    self::assertInstanceOf(BbRunInterface::class, $run);
    $run->setErrorLog('Error: late')->save();
    $this->assertStringContainsString('/' . $target->uuid() . '/', (string) $this->errorLogFile($run)->getFileUri());
    $run = $this->reload('bb_run', $run->id());
    self::assertInstanceOf(BbRunInterface::class, $run);
    $this->assertSame('Error: late', $run->readErrorLog());
  }

  /**
   * An unreadable error log leaves the run overlay without its log zone.
   */
  public function testOverlayDegradesAnUnreadableLog(): void {
    $workspace = $this->provision('Source');
    $run = $this->failedRun($workspace, 'Error: boom');
    // A reader who may read the run's logs.
    $this->setCurrentUser($this->account('reader', ['administer bakers']));
    $this->assertArrayHasKey('log', $this->overlay($run), 'A readable log shows.');

    // A file whose path names another workspace, as after a manual move.
    $file = $this->errorLogFile($run);
    $file->setFileUri('private://bakers-run-logs/00000000-0000-0000-0000-000000000000/x/foreign.log.gz');
    $file->save();

    $build = $this->overlay($run);
    $this->assertArrayHasKey('hero', $build);
    $this->assertArrayNotHasKey('log', $build);
  }

  /**
   * The run overlay's zones, built as the overlay page does.
   *
   * @return array<string, mixed>
   *   The zones.
   */
  private function overlay(BbRunInterface $run): array {
    $definition = $this->container->get('plugin.manager.ui_patterns_prop_type')->getDefinition('slot')['schema'];
    $source = $this->container->get('plugin.manager.ui_patterns_source')->createInstance(
      'bb_run_overlay',
      SourcePluginBase::buildConfiguration('content', $definition, [], []),
    );
    self::assertInstanceOf(BbRunOverlaySource::class, $source);
    $this->container->get('entity_type.manager')->getStorage('file')->resetCache();
    $source->setContextValue('entity', $this->reload('bb_run', $run->id()));
    $build = $source->getPropValue();
    self::assertIsArray($build);
    return $build;
  }

  /**
   * A copy left by a transfer that died mid-request does not block a retry.
   */
  public function testLeftoverCopyDoesNotBlockRetry(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $run = $this->failedRun($source, 'Error: boom');
    $old = (string) $this->errorLogFile($run)->getFileUri();
    $leftover = str_replace((string) $source->uuid(), (string) $target->uuid(), $old);
    $directory = dirname($leftover);
    $this->container->get('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    file_put_contents($leftover, 'stale');

    $this->transfer()->transfer($source, $target, $this->owner);

    $run = $this->reload('bb_run', $run->id());
    self::assertInstanceOf(BbRunInterface::class, $run);
    $this->assertSame('Error: boom', $run->readErrorLog());
  }

}
