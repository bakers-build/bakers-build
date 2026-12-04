<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Workspace;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbVocabulary;
use Drupal\file\FileInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A transfer that fails in any step changes neither workspace.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class WorkspaceTransferRollbackTest extends KernelTestBase {

  use WorkspaceTransferFixtureTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'field', 'filter', 'og', 'island', 'bb_core',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('stream_wrapper.private', 'Drupal\Core\StreamWrapper\PrivateStream')
      ->addTag('stream_wrapper', ['scheme' => 'private']);
    // Runs after every real step.
    $container->register('bb_core_test.failing_transfer_step', FailingTransferStep::class)
      ->addTag('bb_core.workspace_transfer_step', ['priority' => -1000]);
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
   * Every scope column, membership, profile and log path stays as it was.
   */
  public function testFailureLeavesBothUnchanged(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    BbVocabulary::create(['id' => 'label', 'label' => 'label'])->save();
    $this->make('bb_term', ['vid' => 'label', 'name' => 'Urgent', 'workspace_id' => $target->id()]);
    $urgent = $this->make('bb_term', ['vid' => 'label', 'name' => 'urgent', 'workspace_id' => $source->id()]);
    $backend = $this->make('bb_term', ['vid' => 'label', 'name' => 'Backend', 'workspace_id' => $source->id()]);
    $group = $this->make('bb_group', ['name' => 'Clients', 'workspace_id' => $source->id()]);
    $team = $this->make('bb_team', ['name' => 'Second', 'workspace_id' => $source->id()]);
    $project = $this->make('bb_project', ['name' => 'Shop', 'group_id' => $group->id()]);
    $ticket = $this->make('bb_ticket', [
      'title' => 'T',
      'workflow' => 'bb_work',
      'project_id' => $project->id(),
      'labels' => [$urgent->id(), $backend->id()],
    ]);
    $run = $this->make('bb_run', ['ticket_id' => $ticket->id()]);
    self::assertInstanceOf(BbRunInterface::class, $run);
    $run->setErrorLog('Error: boom')->save();
    $joiner = $this->account('joiner');
    $this->addMembership($source, $joiner, ['contributor']);
    $profile = $this->make('bb_profile', ['uid' => $joiner->id(), 'workspace_id' => $source->id(), 'position' => 'Dev']);
    $logFile = $this->reload('bb_run', $run->id())->get('error_log_file')->entity;
    self::assertInstanceOf(FileInterface::class, $logFile);
    $logUri = (string) $logFile->getFileUri();
    $memberships = (int) $this->container->get('database')->select('og_membership')->countQuery()->execute()->fetchField();

    try {
      $this->transfer()->transfer($source, $target, $this->owner);
      self::fail('The transfer did not fail.');
    }
    catch (\RuntimeException $e) {
      $this->assertSame('The last step failed.', $e->getMessage());
    }

    foreach ([$group, $team, $urgent, $backend, $profile] as $entity) {
      $this->assertSame((int) $source->id(), $this->workspaceOf($entity), $entity->getEntityTypeId() . ' stayed');
    }
    $labels = array_map('intval', array_column($this->reload('bb_ticket', $ticket->id())->get('labels')->getValue(), 'target_id'));
    sort($labels);
    $this->assertSame([(int) $urgent->id(), (int) $backend->id()], $labels);
    $this->assertSame($memberships, (int) $this->container->get('database')->select('og_membership')->countQuery()->execute()->fetchField());
    $this->container->get('entity_type.manager')->getStorage('file')->resetCache();
    $this->assertSame($logUri, (string) $this->reload('file', $logFile->id())->get('uri')->value);
    $this->assertFileExists($logUri);
    $this->assertDirectoryDoesNotExist('private://bakers-run-logs/' . $target->uuid() . '/' . $run->uuid());
    $run = $this->reload('bb_run', $run->id());
    self::assertInstanceOf(BbRunInterface::class, $run);
    $this->assertSame('Error: boom', $run->readErrorLog());
  }

  /**
   * A failed transfer tells the owner that nothing moved; no error page.
   */
  public function testFormReportsFailedTransfer(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $group = $this->make('bb_group', ['name' => 'Clients', 'workspace_id' => $source->id()]);
    $form_object = $this->container->get('entity_type.manager')->getFormObject('bb_workspace', 'transfer');
    $form_object->setEntity($source);
    $form_state = (new FormState())->setStorage(['target' => (int) $target->id()])->setValue('confirm_slug', $source->getSlug());

    $this->container->get('form_builder')->submitForm($form_object, $form_state);

    $errors = array_map(fn($m) => strip_tags((string) $m), $this->container->get('messenger')->messagesByType('error'));
    $this->assertSame(['The transfer failed; nothing was moved.'], $errors);
    $this->assertSame((int) $source->id(), $this->workspaceOf($group));
  }

}
