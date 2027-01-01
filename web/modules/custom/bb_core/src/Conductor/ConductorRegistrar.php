<?php

declare(strict_types=1);

namespace Drupal\bb_core\Conductor;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Access\BbRankCapabilityInterface;
use Drupal\bb_core\Access\BbWorkspaceReadScopeInterface;
use Drupal\bb_core\Access\WorkspaceResolverInterface;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachineInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Upserts a conductor registration on heartbeat — server-side self-heal.
 *
 * A heartbeat is authoritative: it (re)creates the owner's conductor by
 * conductor_id if it is missing (healed after a delete/wipe), refreshes its
 * lease timestamps and load, links it to a bb_machine host row, and brings
 * it online. Concurrent-run capacity is written on the machine only. It never
 * enables a disabled conductor or machine.
 */
final class ConductorRegistrar {

  private const DEFAULT_LEASE_SECONDS = 300;

  /**
   * Resolves project / host / workspace from heartbeat attributes.
   */
  private readonly HeartbeatRegistrationResolver $registration;

  /**
   * Maps a new conductor_id onto an existing conductor, or refuses it.
   */
  private readonly ConductorTakeover $takeover;

  /**
   * Finds an account's conductor by its registration id.
   */
  private readonly ConductorLookup $lookup;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TimeInterface $time,
    private readonly LockBackendInterface $lock,
    BbWorkspaceReadScopeInterface $readScope,
    BbRankCapabilityInterface $rankCapability,
    WorkspaceResolverInterface $workspaceResolver,
  ) {
    $this->registration = new HeartbeatRegistrationResolver($entityTypeManager, $readScope, $rankCapability, $workspaceResolver);
    $this->takeover = new ConductorTakeover($entityTypeManager);
    $this->lookup = new ConductorLookup($entityTypeManager, $this->registration);
  }

  /**
   * Records a heartbeat, creating the conductor (and machine) if needed.
   *
   * @param \Drupal\Core\Session\AccountInterface $owner
   *   The authenticated conductor owner.
   * @param array<string, mixed> $attrs
   *   Registration attributes: conductor_id, host_key (the machine_id),
   *   machine_label, ssh_user, project, states, label, workspace_root,
   *   current_load, lease_seconds, last_pid, conductor_name, daemon (none,
   *   installed or running; stored on the machine), connection_url and
   *   vpn_joined (MachineAddressReport), executor (cleared when missing).
   *
   * @return \Drupal\bb_core\Entity\BbConductorInterface
   *   The upserted conductor.
   */
  public function heartbeat(AccountInterface $owner, array $attrs): BbConductorInterface {
    if (array_key_exists('connection_url', $attrs) && $attrs['connection_url'] !== NULL && !MachineConnectionUrl::isValid($attrs['connection_url'])) {
      throw new UnprocessableEntityHttpException('Invalid machine connection URL.');
    }
    $conductorId = $this->registration->conductorId($attrs);
    $hostKey = $this->registration->hostKey($attrs);
    // Resolved on every heartbeat, so an owner who lost access is refused
    // before any write.
    $projectId = $this->registration->projectId($attrs, $owner);
    return $this->locked($conductorId, fn () => $this->register($owner, $conductorId, $hostKey, $projectId, $attrs));
  }

  /**
   * Whether the account owns the conductor and may still register it.
   *
   * The heartbeat's own check: an owner who left the conductor's workspace
   * keeps the conductor row, not its inbox or addon registration.
   */
  public function serves(BbConductorInterface $conductor, AccountInterface $account): bool {
    return $this->lookup->serves($conductor, $account);
  }

  /**
   * The caller's own conductor with that registration id.
   *
   * @param string $registrationId
   *   The conductor's `conductor_id`.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The caller.
   * @param bool $requireActive
   *   Whether an inactive conductor is refused. Pass FALSE for work in flight,
   *   or where the caller answers an inactive conductor itself.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
   *   When the id is empty or nobody holds it.
   * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException
   *   When the caller does not serve the conductor, or it is inactive and an
   *   active one is required.
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  public function callerConductor(string $registrationId, AccountInterface $account, bool $requireActive = TRUE): BbConductorInterface {
    return $this->lookup->forCaller($registrationId, $account, $requireActive);
  }

  /**
   * Runs one registration step while holding the lock for a conductor_id.
   *
   * Between a read and its save, a concurrent registration from another host
   * could otherwise bind the identity to its own machine. A short overlap
   * (poll during a tick) waits once before it is refused.
   *
   * @param string $conductorId
   *   The registration key to lock.
   * @param callable(): \Drupal\bb_core\Entity\BbConductorInterface $step
   *   The step to run under the lock.
   */
  private function locked(string $conductorId, callable $step): BbConductorInterface {
    // Owner-less: two owners registering one id must not both pass
    // ConductorTakeover::refuseForeignConductorId().
    $lock_name = 'bb_conductor_register:' . $conductorId;
    if (!$this->lock->acquire($lock_name)
      && ($this->lock->wait($lock_name, 5) || !$this->lock->acquire($lock_name))) {
      throw new ConflictHttpException(sprintf('Runner "%s" is being registered concurrently; retry.', $conductorId));
    }
    try {
      return $step();
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Finds, takes over or creates the conductor for a registration.
   *
   * @param \Drupal\Core\Session\AccountInterface $owner
   *   The authenticated conductor owner.
   * @param string $conductorId
   *   Registration key.
   * @param string $hostKey
   *   The registering host.
   * @param int $projectId
   *   Project entity id.
   * @param array<string, mixed> $attrs
   *   Registration attributes.
   */
  private function register(AccountInterface $owner, string $conductorId, string $hostKey, int $projectId, array $attrs): BbConductorInterface {
    $existing = $this->lookup->owned($owner, $conductorId);
    if ($existing === NULL) {
      $this->takeover->refuseForeignConductorId($owner, $conductorId);
      $match = $this->takeover->match($owner, $hostKey, $projectId, $attrs);
      if ($match !== NULL) {
        // An old CLI may still heartbeat under the adopted conductor's old id.
        return $this->locked((string) $match->get('conductor_id')->value, function () use ($owner, $match, $conductorId, $hostKey, $projectId, $attrs) {
          $fresh = $this->takeover->unchanged($match, $this->entityTypeManager->getStorage('bb_conductor')->loadUnchanged($match->id()));
          $fresh->set('conductor_id', $conductorId);
          return $this->upsert($owner, $fresh, $conductorId, $hostKey, $projectId, $attrs);
        });
      }
    }
    return $this->upsert($owner, $existing, $conductorId, $hostKey, $projectId, $attrs);
  }

  /**
   * Upserts the conductor and its machine while holding the identity lock.
   *
   * @param \Drupal\Core\Session\AccountInterface $owner
   *   The authenticated conductor owner.
   * @param \Drupal\bb_core\Entity\BbConductorInterface|null $existing
   *   The conductor to refresh, or NULL to create one.
   * @param string $conductorId
   *   Registration key.
   * @param string $hostKey
   *   The registering host.
   * @param int $projectId
   *   Project entity id.
   * @param array<string, mixed> $attrs
   *   Registration attributes.
   */
  private function upsert(AccountInterface $owner, ?BbConductorInterface $existing, string $conductorId, string $hostKey, int $projectId, array $attrs): BbConductorInterface {
    if ($existing !== NULL) {
      $this->refuseRebinding($owner, $existing, $hostKey, $projectId, (string) $attrs['project']);
    }
    $machine = $this->loadOrCreateMachine($owner, $hostKey, $attrs);
    MachineAddressReport::apply($machine, $attrs);
    if (in_array($attrs['daemon'] ?? NULL, ['none', 'installed', 'running'], TRUE)) {
      $machine->set('daemon', $attrs['daemon']);
    }
    ConductorActivity::keepStored($this->entityTypeManager, $machine);
    $machine->save();

    $conductor = $existing ?? $this->create($owner, $conductorId, $projectId, $attrs);

    $now = $this->time->getRequestTime();
    $lease = isset($attrs['lease_seconds']) && is_numeric($attrs['lease_seconds'])
      ? (int) $attrs['lease_seconds']
      : self::DEFAULT_LEASE_SECONDS;

    $conductor->set('last_seen', $now);
    $conductor->set('lease_expires_at', $now + $lease);
    // Telemetry only — capacity SoT is bb_machine. A registration that
    // omits current_load must not overwrite a live process's reported load;
    // an explicit zero still clears it. New rows start at zero.
    if (array_key_exists('current_load', $attrs) && is_numeric($attrs['current_load'])) {
      $conductor->set('reported_load', (int) $attrs['current_load']);
    }
    elseif ($conductor->isNew()) {
      $conductor->set('reported_load', 0);
    }
    $conductor->set('machine', $machine);
    foreach ($this->refreshableValues($attrs) as $field => $value) {
      $conductor->set($field, $value);
    }
    $conductor->setStatus('online');
    ConductorActivity::keepStored($this->entityTypeManager, $conductor);
    $conductor->save();

    $this->recomputeMachineLoad($machine);
    return $conductor;
  }

  /**
   * Refuses a heartbeat that would rebind an existing conductor.
   *
   * Runs before any write so the established binding, its history and the
   * loads stay untouched.
   *
   * @param \Drupal\Core\Session\AccountInterface $owner
   *   The authenticated conductor owner.
   * @param \Drupal\bb_core\Entity\BbConductorInterface $existing
   *   The owner's conductor for this conductor_id.
   * @param string $hostKey
   *   The registering host.
   * @param int $projectId
   *   The project resolved for the heartbeat.
   * @param string $project
   *   The project name the heartbeat sent.
   */
  private function refuseRebinding(AccountInterface $owner, BbConductorInterface $existing, string $hostKey, int $projectId, string $project): void {
    // Access was checked for the named project only; a conductor moved to
    // another project keeps heartbeating only while its owner may use that one.
    $stored = (int) $existing->get('project_id')->target_id;
    if ($stored !== $projectId && !$this->registration->mayRegister($owner, $stored)) {
      throw $this->registration->notFound($project);
    }
    // Another machine means another conductor.
    $bound = $existing->getMachine();
    if ($bound !== NULL && (string) $bound->get('host_key')->value !== $hostKey) {
      throw new UnprocessableEntityHttpException(sprintf(
        'Runner "%s" is bound to another machine; register this machine with another runner id.',
        $existing->get('conductor_id')->value,
      ));
    }
  }

  /**
   * Marks a conductor offline and recomputes its host aggregate.
   *
   * Does not create a conductor. Repeating the call keeps the row offline
   * with a zero load and a lease that expires at the current request time.
   */
  public function offline(BbConductorInterface $conductor): BbConductorInterface {
    $conductor->setStatus('offline');
    $conductor->set('lease_expires_at', $this->time->getRequestTime());
    $conductor->set('reported_load', 0);
    ConductorActivity::keepStored($this->entityTypeManager, $conductor);
    $conductor->save();
    $machine = $conductor->getMachine();
    if ($machine instanceof BbMachineInterface) {
      $this->recomputeMachineLoad($machine);
    }
    return $conductor;
  }

  /**
   * Creates (heals) a conductor from the heartbeat's registration attributes.
   *
   * @param \Drupal\Core\Session\AccountInterface $owner
   *   The conductor owner.
   * @param string $conductorId
   *   Registration key.
   * @param int $projectId
   *   Project entity id.
   * @param array<string, mixed> $attrs
   *   Registration attributes.
   */
  private function create(AccountInterface $owner, string $conductorId, int $projectId, array $attrs): BbConductorInterface {
    $values = [
      'conductor_id' => $conductorId,
      'owner_user_id' => $owner->id(),
      'project_id' => $projectId,
      'status' => 'online',
    ] + $this->optionalConductorValues($attrs);
    $conductor = $this->entityTypeManager->getStorage('bb_conductor')->create($values);
    if (!$conductor instanceof BbConductorInterface) {
      throw new UnprocessableEntityHttpException('Could not create runner.');
    }
    return $conductor;
  }

  /**
   * Loads or creates the owner's machine for a host_key.
   *
   * The budget (`max_parallel`) is a backend setting: a new machine takes the
   * field default and only the machine form changes it; heartbeats never do.
   *
   * @param \Drupal\Core\Session\AccountInterface $owner
   *   The machine owner.
   * @param string $hostKey
   *   The machine_id from machine.config.js.
   * @param array<string, mixed> $attrs
   *   Registration attributes: `machine_label` at creation and while the
   *   name is still the host key; `ssh_user` at creation only.
   */
  private function loadOrCreateMachine(AccountInterface $owner, string $hostKey, array $attrs): BbMachineInterface {
    // The name field holds 255 characters.
    $label = is_string($attrs['machine_label'] ?? NULL) ? mb_substr(trim($attrs['machine_label']), 0, 255) : '';
    $storage = $this->entityTypeManager->getStorage('bb_machine');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('owner_user_id', $owner->id())
      ->condition('host_key', $hostKey)
      ->range(0, 1)
      ->execute();
    if ($ids !== []) {
      $machine = $storage->load(reset($ids));
      if ($machine instanceof BbMachineInterface) {
        // A machine registered before it had a label is named after its key.
        if ($label !== '' && $machine->label() === $hostKey) {
          $machine->set('name', $label);
        }
        return $machine;
      }
    }
    $machine = $storage->create([
      'name' => $label !== '' ? $label : $hostKey,
      'host_key' => $hostKey,
      'owner_user_id' => $owner->id(),
      'current_load' => 0,
    ]);
    if (!$machine instanceof BbMachineInterface) {
      throw new UnprocessableEntityHttpException('Could not create machine.');
    }
    // Only here: a later report must not change who signs in as whom.
    $this->takeSshUser($machine, $attrs['ssh_user'] ?? NULL);
    return $machine;
  }

  /**
   * Gives a new machine the reported SSH user; an unusable one leaves bakers.
   */
  private function takeSshUser(BbMachineInterface $machine, mixed $reported): void {
    if (!is_string($reported) || $reported === '') {
      return;
    }
    $ssh_user = $machine->get('ssh_user');
    $ssh_user->setValue($reported);
    if ($ssh_user->validate()->count() > 0) {
      $ssh_user->applyDefaultValue();
    }
  }

  /**
   * Sums reported_load of online conductors on this machine into current_load.
   */
  private function recomputeMachineLoad(BbMachineInterface $machine): void {
    $storage = $this->entityTypeManager->getStorage('bb_conductor');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('machine', $machine->id())
      ->condition('status', 'online')
      ->execute();
    $sum = 0;
    foreach ($storage->loadMultiple($ids) as $conductor) {
      if ($conductor instanceof BbConductorInterface) {
        $sum += (int) $conductor->get('reported_load')->value;
      }
    }
    $machine->setCurrentLoad($sum);
    ConductorActivity::keepStored($this->entityTypeManager, $machine);
    $machine->save();
  }

  /**
   * Extracts optional create-time conductor attributes (no capacity fields).
   *
   * @param array<string, mixed> $attrs
   *   Registration attributes.
   *
   * @return array<string, mixed>
   *   Values safe to pass to entity create.
   */
  private function optionalConductorValues(array $attrs): array {
    $values = [];
    if (isset($attrs['label']) && is_string($attrs['label'])) {
      $values['label'] = $attrs['label'];
    }
    if (isset($attrs['workspace_root']) && is_string($attrs['workspace_root'])) {
      $values['workspace_root'] = $attrs['workspace_root'];
    }
    if (isset($attrs['states']) && is_array($attrs['states'])) {
      $values['states'] = array_values(array_filter($attrs['states'], 'is_string'));
    }
    return $values + $this->refreshableValues($attrs);
  }

  /**
   * Extracts attributes a heartbeat refreshes on an existing conductor.
   *
   * @param array<string, mixed> $attrs
   *   Registration attributes.
   *
   * @return array<string, mixed>
   *   Values applied on every heartbeat.
   */
  private function refreshableValues(array $attrs): array {
    // Set even when missing: an older CLI after a newer one never names it, so
    // the stored value would be a guess. The field holds 255 characters.
    $executor = $attrs['executor'] ?? NULL;
    $values = ['executor' => is_string($executor) && mb_strlen($executor) <= 255 ? $executor : NULL];
    if (isset($attrs['workspace_root']) && is_string($attrs['workspace_root'])) {
      $values['workspace_root'] = $attrs['workspace_root'];
    }
    if (isset($attrs['last_pid']) && is_numeric($attrs['last_pid'])) {
      $values['last_pid'] = (int) $attrs['last_pid'];
    }
    if (isset($attrs['conductor_name']) && is_string($attrs['conductor_name'])) {
      $values['conductor_name'] = $attrs['conductor_name'];
    }
    return $values;
  }

}
