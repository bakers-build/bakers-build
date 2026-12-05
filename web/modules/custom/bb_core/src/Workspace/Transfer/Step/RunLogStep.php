<?php

declare(strict_types=1);

namespace Drupal\bb_core\Workspace\Transfer\Step;

use Drupal\Core\Database\Connection;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\RunLog\RunLogStore;
use Drupal\bb_core\Workspace\Transfer\TransferContext;
use Drupal\bb_core\Workspace\Transfer\TransferInventory;
use Drupal\bb_core\Workspace\Transfer\WorkspaceTransferStepInterface;

/**
 * Moves the run logs into the target workspace's directory.
 *
 * `RunLogStore` refuses a file whose path names another workspace than the
 * run resolves to. Each log is copied and its managed file repointed inside
 * the transaction; the originals go after the commit, the copies on a
 * rollback.
 */
final class RunLogStep implements WorkspaceTransferStepInterface {

  use StringTranslationTrait;

  public function __construct(
    private readonly Connection $database,
    private readonly FileSystemInterface $fileSystem,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function inventory(BbWorkspaceInterface $source, BbWorkspaceInterface $target): TransferInventory {
    return (new TransferInventory())->count((string) $this->t('Run logs'), count($this->files($source)));
  }

  /**
   * {@inheritdoc}
   */
  public function apply(TransferContext $context): void {
    $from = $this->prefix($context->source);
    $to = $this->prefix($context->target);
    $originals = [];
    $copies = [];
    try {
      foreach ($this->files($context->source) as $fid => $uri) {
        $destination = $to . substr($uri, strlen($from));
        $directory = $this->fileSystem->dirname($destination);
        $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
        // Replace: a copy left by a transfer that died is the same log.
        $copies[] = $this->fileSystem->copy($uri, $destination, FileExists::Replace);
        $this->database->update('file_managed')->fields(['uri' => $destination])->condition('fid', $fid)->execute();
        $originals[] = $uri;
        $context->touch('file', [$fid]);
      }
    }
    catch (\Throwable $error) {
      $this->deleteCopies($copies);
      throw $error;
    }
    // A later step can still fail; the copies go with its rollback.
    $context->onRollback(function () use ($copies): void {
      $this->deleteCopies($copies);
    });
    $context->afterCommit(function () use ($originals): void {
      foreach ($originals as $uri) {
        $this->fileSystem->delete($uri);
        $this->removeIfEmpty($this->fileSystem->dirname($uri));
      }
    });
  }

  /**
   * Deletes copied logs and the directories they emptied.
   *
   * @param list<string> $copies
   *   The copied URIs.
   */
  private function deleteCopies(array $copies): void {
    foreach ($copies as $copy) {
      $this->fileSystem->delete($copy);
      $this->removeIfEmpty($this->fileSystem->dirname($copy));
    }
  }

  /**
   * Removes an emptied run directory; a late write keeps it.
   *
   * @SuppressWarnings("PHPMD.ErrorControlOperator")
   */
  private function removeIfEmpty(string $directory): void {
    @rmdir($directory);
  }

  /**
   * The managed run-log files under a workspace's directory, keyed by fid.
   *
   * @return array<int, string>
   *   The URIs.
   */
  private function files(BbWorkspaceInterface $workspace): array {
    return $this->database->select('file_managed', 'f')
      ->fields('f', ['fid', 'uri'])
      ->condition('uri', $this->database->escapeLike($this->prefix($workspace)) . '%', 'LIKE')
      ->execute()
      ->fetchAllKeyed();
  }

  /**
   * The log directory prefix of a workspace.
   */
  private function prefix(BbWorkspaceInterface $workspace): string {
    return sprintf('private://%s/%s/', RunLogStore::DIRECTORY, $workspace->uuid());
  }

}
