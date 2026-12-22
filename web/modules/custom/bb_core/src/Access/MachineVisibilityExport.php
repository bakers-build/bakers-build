<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\Core\DestructableInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;

/**
 * Writes machine visibility to a file for the private-network policy sync.
 *
 * Per machine its network's login server and the e-mails of its active
 * viewers, plus the active accounts, so the sync finds everyone else's devices
 * after a block, a deletion or a changed e-mail. Only containers that mount the
 * file's volume read it, so no account, permission or endpoint guards it. The
 * setting `bb_vpn_visibility_file` names the file; without it nothing is
 * written.
 */
final class MachineVisibilityExport implements DestructableInterface {

  /**
   * Whether this request changed something the file is computed from.
   */
  private bool $changed = FALSE;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly MachineVisibilityInterface $visibility,
    private readonly WorkspaceResolver $workspaces,
    private readonly MemoryCacheInterface $memoryCache,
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
   * @return array{machines: list<array{machine_id: string, login_server: string|null, viewers: list<string>}>, accounts: list<array{id: string, mail: string}>}
   *   Machines by machine_id with their login server and their viewers'
   *   e-mails, and the active accounts that have an e-mail, by e-mail.
   */
  private function build(): array {
    // Another request may have changed what this one loaded before the lock.
    // Its save already cleared the persistent cache, which all requests share.
    $this->visibility->reset();
    $this->workspaces->reset();
    $this->memoryCache->deleteAll();
    $login_servers = $this->loginServers();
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
        'login_server' => $login_servers[(int) $machine->id()] ?? NULL,
        'viewers' => $this->mails($viewers),
      ];
    }
    usort($machines, static fn (array $a, array $b): int => strcmp($a['machine_id'], $b['machine_id']));
    $active = $users->getQuery()->accessCheck(FALSE)->condition('status', 1)->exists('mail')->sort('mail')->execute();
    $accounts = [];
    foreach ($users->loadMultiple($active) as $user) {
      if ($user instanceof UserInterface && $user->getEmail()) {
        // The ID is the subject of a sign-in to the network beside this server.
        $accounts[] = ['id' => (string) $user->id(), 'mail' => $user->getEmail()];
      }
    }
    return ['machines' => $machines, 'accounts' => $accounts];
  }

  /**
   * The login server of each machine's network.
   *
   * A machine has no workspace of its own; its runners' projects do. It joins
   * one network only, so login servers on two different hosts count as none: no
   * access rather than access through the wrong network.
   *
   * @return array<int, string>
   *   Login server URLs by machine id; a machine without one is absent.
   */
  private function loginServers(): array {
    $found = [];
    foreach ($this->entityTypeManager->getStorage('bb_conductor')->loadMultiple() as $runner) {
      assert($runner instanceof BbConductorInterface);
      $workspace = $this->workspaces->resolve($runner);
      // The field is absent until the workspace declares it.
      $server = $workspace?->hasField('vpn_login_server') ? (string) $workspace->get('vpn_login_server')->value : '';
      if ($server !== '') {
        $found[(int) $runner->get('machine')->target_id][$this->host($server)] = $server;
      }
    }
    return array_map(
      static fn (array $servers): string => (string) reset($servers),
      array_filter($found, static fn (array $servers): bool => count($servers) === 1),
    );
  }

  /**
   * The host a login server URL names, as the policy sync compares it.
   *
   * @return string
   *   The lowercase host, with its port unless that is the scheme's default;
   *   the text itself when it names no host.
   */
  private function host(string $server): string {
    $url = parse_url($server);
    if (!isset($url['host'])) {
      return $server;
    }
    $default = ['http' => 80, 'https' => 443][strtolower($url['scheme'] ?? '')] ?? NULL;
    $port = $url['port'] ?? $default;
    return strtolower($url['host']) . ($port === $default ? '' : ':' . $port);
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
