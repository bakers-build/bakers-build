<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\DestructableInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;

/**
 * Writes machine visibility to a file for the private-network policy sync.
 *
 * Per machine the e-mails of its active viewers, plus the e-mails of blocked
 * accounts. Only containers that mount the file's volume read it, so no
 * account, permission or endpoint guards it. The setting
 * `bb_vpn_visibility_file` names the file; without it nothing is written.
 */
final class MachineVisibilityExport implements DestructableInterface {

  /**
   * Whether this request changed something the file is computed from.
   */
  private bool $changed = FALSE;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly MachineVisibilityInterface $visibility,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Marks the file stale; it is rewritten once when the request ends.
   */
  public function markChanged(): void {
    $this->changed = TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function destruct(): void {
    if ($this->changed) {
      $this->changed = FALSE;
      $this->write();
    }
  }

  /**
   * Rewrites the file now; a failure is logged, never thrown.
   */
  public function write(): void {
    $path = (string) Settings::get('bb_vpn_visibility_file', '');
    if ($path === '') {
      return;
    }
    try {
      $this->publish($path);
    }
    catch (\Throwable $e) {
      $this->logger->error('Machine visibility file @path not written: @message', [
        '@path' => $path,
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Computes and replaces the file, one request at a time.
   *
   * The lock is held from reading to renaming, so a slower request never
   * publishes older access over a revocation. All writers share the volume.
   *
   * @throws \RuntimeException
   *   When the file cannot be locked or written.
   */
  private function publish(string $path): void {
    if (!is_dir(dirname($path)) || !is_writable(dirname($path))) {
      throw new \RuntimeException('its directory is missing or not writable');
    }
    $lock = fopen($path . '.lock', 'c');
    if ($lock === FALSE || !flock($lock, LOCK_EX)) {
      throw new \RuntimeException('its lock file cannot be locked');
    }
    try {
      $json = json_encode($this->build(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
      // Same directory, then rename: a reader never sees a partial file.
      $temp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
      if (file_put_contents($temp, $json) === FALSE || !chmod($temp, 0644) || !rename($temp, $path)) {
        if (file_exists($temp)) {
          unlink($temp);
        }
        throw new \RuntimeException('writing or renaming the temporary file failed');
      }
    }
    finally {
      flock($lock, LOCK_UN);
    }
  }

  /**
   * The file's content.
   *
   * @return array{machines: list<array{machine_id: string, viewers: list<string>}>, blocked: list<string>}
   *   Machines by machine_id with their viewers' e-mails, and blocked e-mails.
   */
  private function build(): array {
    $this->visibility->reset();
    // Another request may have changed what this one loaded before the lock.
    foreach (['user', 'og_membership', 'bb_team', 'bb_machine'] as $type) {
      $this->entityTypeManager->getStorage($type)->resetCache();
    }
    $users = $this->entityTypeManager->getStorage('user');
    $machines = [];
    foreach ($this->entityTypeManager->getStorage('bb_machine')->loadMultiple() as $machine) {
      assert($machine instanceof BbMachineInterface);
      $viewers = array_filter(
        $users->loadMultiple($this->visibility->viewerIds($machine)),
        static fn ($user): bool => $user instanceof UserInterface && $user->isActive(),
      );
      $machines[] = [
        'machine_id' => (string) $machine->get('host_key')->value,
        'viewers' => $this->mails($viewers),
      ];
    }
    usort($machines, static fn (array $a, array $b): int => strcmp($a['machine_id'], $b['machine_id']));
    $blocked = $users->getQuery()->accessCheck(FALSE)->condition('status', 0)->condition('uid', 0, '>')->execute();
    return ['machines' => $machines, 'blocked' => $this->mails($users->loadMultiple($blocked))];
  }

  /**
   * The sorted, non-empty e-mails of users.
   *
   * @param array<\Drupal\Core\Entity\EntityInterface> $users
   *   The users.
   *
   * @return list<string>
   *   Their e-mails, ascending.
   */
  private function mails(array $users): array {
    $mails = [];
    foreach ($users as $user) {
      if ($user instanceof UserInterface && $user->getEmail()) {
        $mails[] = $user->getEmail();
      }
    }
    sort($mails);
    return $mails;
  }

}
