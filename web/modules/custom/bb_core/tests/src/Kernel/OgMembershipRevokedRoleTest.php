<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\ContentEntityStorageBase;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\og\OgMembershipInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A revoked team role stays revoked when a racing load caches a stale copy.
 *
 * Request A reads the membership row while it holds the lead role; the role
 * is revoked (the save deletes the cache entry); request A then writes what
 * it read through core's own setPersistentCache(). The next request must not
 * see the lead role.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class OgMembershipRevokedRoleTest extends KernelTestBase {

  use UserCreationTrait;
  use OgScopeFixtureTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'field', 'og', 'bb_core',
  ];

  /**
   * A racing stale load does not bring a revoked lead role back.
   */
  public function testRevokedLeadRoleStaysRevokedAfterStaleLoad(): void {
    foreach (['user', 'og_membership', 'bb_workspace', 'bb_team'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user']);
    $this->installOgScopeFixture();
    $this->createUser([], 'uid1-dummy');
    $owner = $this->createUser([], 'owner');
    $mate = $this->createUser([], 'crew-mate');
    self::assertInstanceOf(UserInterface::class, $owner);
    self::assertInstanceOf(UserInterface::class, $mate);
    $etm = $this->container->get('entity_type.manager');
    $workspace = $etm->getStorage('bb_workspace')->create([
      'name' => 'Home',
      'slug' => 'home',
      'uid' => $owner->id(),
    ]);
    $workspace->save();
    $team = $etm->getStorage('bb_team')->create([
      'name' => 'North Crew',
      'workspace_id' => $workspace->id(),
      'uid' => $owner->id(),
    ]);
    $team->save();
    $capability = $this->container->get('bb_core.rank_capability');

    $membership = $this->addMembership($team, $mate, ['lead']);
    self::assertTrue(
      $capability->hasGroupPermission($mate, 'view bakers figure team_members', $team),
      'A team lead is disclosed team_members.',
    );

    $storage = $etm->getStorage('og_membership');
    self::assertInstanceOf(ContentEntityStorageBase::class, $storage);
    // Request A reads the row while the lead role is held, as its own copy.
    $storage->resetCache();
    $loaded = $storage->loadUnchanged($membership->id());
    self::assertInstanceOf(OgMembershipInterface::class, $loaded);
    $stale = clone $loaded;
    self::assertContains('bb_team-bb_team-lead', $stale->getRolesIds());

    $membership->setRoles([])->save();

    // Request A finishes its load and hands its copy to the persistent cache.
    (fn (array $entities) => $this->setPersistentCache($entities))->call($storage, [$membership->id() => $stale]);

    // A new request: only the persistent bins survive.
    $this->container->get('entity.memory_cache')->deleteAll();
    $this->container->get('cache.static')->deleteAll();
    $capability->reset();

    self::assertFalse(
      $capability->hasGroupPermission($mate, 'view bakers figure team_members', $team),
      'A member whose lead role was revoked is not disclosed team_members.',
    );
  }

}
