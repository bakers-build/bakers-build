<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel;

use Drupal\bb_api_key\ServiceAccountProvisioner;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\og\Og;
use Drupal\og\OgMembershipInterface;
use Drupal\Tests\bb_api_key\Kernel\Tool\ProvisionerToolTestBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The provisioner flag and creator: immutable, and every write path obeys.
 */
#[Group('bb_api_key')]
#[RunTestsInSeparateProcesses]
final class ServiceAccountProvisionerTest extends ProvisionerToolTestBase {

  /**
   * The admin path sets the flag on request only; bots never carry it.
   */
  public function testAdminPathSetsFlagAndCreator(): void {
    self::assertTrue($this->provisioner()->isProvisioner($this->provisioner));
    self::assertSame((int) $this->lead->id(), $this->provisioner()->creatorId($this->provisioner));
    $plain = $this->serviceAccount('plain', $this->foreignTeam);
    self::assertFalse($this->provisioner()->isProvisioner($plain));

    // A provisioner cannot hand the flag on.
    $workspace = $this->workspace;
    assert($workspace instanceof BbWorkspaceInterface);
    $this->expectException(\InvalidArgumentException::class);
    $this->manager()->create($workspace, $this->ownTeam, 'heir', 'guest', 'member', $this->expiry(), $this->provisioner, '', TRUE);
  }

  /**
   * Neither the flag nor the creator changes after the first save.
   */
  public function testFlagAndCreatorAreImmutable(): void {
    $bot = $this->bot();
    foreach ([
      [ServiceAccountProvisioner::PROVISIONER_FIELD, TRUE],
      [ServiceAccountProvisioner::CREATOR_FIELD, $this->lead->id()],
      [ServiceAccountProvisioner::CREATOR_FIELD, NULL],
    ] as [$field, $value]) {
      $copy = $this->reloadUser($bot);
      $copy->set($field, $value);
      try {
        $copy->save();
        self::fail("$field changed.");
      }
      catch (EntityStorageException $error) {
        self::assertStringContainsString('cannot be changed once set', $error->getMessage());
      }
    }
    $stored = $this->reloadUser($bot);
    self::assertFalse($this->provisioner()->isProvisioner($stored));
    self::assertSame((int) $this->provisioner->id(), $this->provisioner()->creatorId($stored));
  }

  /**
   * A direct membership save, the JSON:API path, obeys the same rule.
   */
  public function testDirectTeamMembershipSaveObeysOwnership(): void {
    $bot = $this->bot();
    $second = $this->team('Second crew', $this->provisioner);
    Og::createMembership($second, $bot)->save();
    self::assertNotNull(Og::getMembership($second, $bot));
    Og::createMembership($this->foreignTeam, $bot)->save();
    self::assertNotNull(Og::getMembership($this->foreignTeam, $bot));

    $southTeam = $this->otherWorkspaceTeam();
    try {
      Og::createMembership($southTeam, $bot)->save();
      self::fail('A bot joined a team outside its creator\'s workspace.');
    }
    catch (EntityStorageException $error) {
      self::assertStringContainsString('only join a team inside its own workspace', $error->getMessage());
    }
    $adminMade = $this->serviceAccount('automation', $this->foreignTeam);
    $this->expectException(EntityStorageException::class);
    Og::createMembership($second, $adminMade)->save();
  }

  /**
   * The provisioner may not edit or remove a workspace membership.
   */
  public function testNoWorkspaceMembershipAccess(): void {
    $bot = $this->bot();
    foreach ([$bot, $this->provisioner, $this->actor] as $member) {
      $membership = Og::getMembership($this->workspace, $member);
      self::assertInstanceOf(OgMembershipInterface::class, $membership);
      self::assertFalse($membership->access('update', $this->provisioner), 'update');
      self::assertFalse($membership->access('delete', $this->provisioner), 'delete');
    }
  }

  /**
   * The provisioner cannot take over a team it does not own.
   */
  public function testCannotTakeOverForeignTeam(): void {
    // Entity update gates a JSON:API PATCH of `owner_user_id`.
    self::assertFalse($this->foreignTeam->access('update', $this->provisioner));
  }

  /**
   * Disabling stays with the workspace administrator.
   */
  public function testProvisionerCannotDisable(): void {
    $bot = $this->bot();
    try {
      $this->manager()->disable($bot, $this->provisioner);
      self::fail('A provisioner disabled a bot.');
    }
    catch (\InvalidArgumentException) {
      self::assertTrue($this->reloadUser($bot)->isActive());
    }
    $this->manager()->disable($bot, $this->lead);
    self::assertFalse($this->reloadUser($bot)->isActive());
  }

  /**
   * A provisioner renews its bots' keys with a date, never without one.
   */
  public function testProvisionerIssuesNoPermanentKey(): void {
    $bot = $this->bot();
    $workspace = $this->workspace;
    assert($workspace instanceof BbWorkspaceInterface);
    $botsBefore = $this->createdBy($this->provisioner);

    $attempts = [
      fn () => $this->manager()->issueKey($bot, NULL, $this->provisioner),
      fn () => $this->manager()->create($workspace, $this->ownTeam, 'heir', 'guest', 'member', NULL, $this->provisioner),
    ];
    foreach ($attempts as $attempt) {
      try {
        $attempt();
        self::fail('A provisioner issued a permanent key.');
      }
      catch (\InvalidArgumentException $error) {
        self::assertStringContainsString('does not administer', $error->getMessage());
      }
    }
    self::assertCount(1, $this->manager()->managedConsumers($bot));
    self::assertSame($botsBefore, $this->createdBy($this->provisioner));
  }

  /**
   * A bot of the provisioner, created through the manager as the provisioner.
   */
  private function bot(): UserInterface {
    $workspace = $this->workspace;
    assert($workspace instanceof BbWorkspaceInterface);
    return $this->manager()->create($workspace, $this->ownTeam, 'bot', 'guest', 'member', $this->expiry(), $this->provisioner)['user'];
  }

  /**
   * The stored user, uncached.
   */
  private function reloadUser(UserInterface $user): UserInterface {
    $stored = $this->container->get('entity_type.manager')->getStorage('user')->loadUnchanged($user->id());
    assert($stored instanceof UserInterface);
    return $stored;
  }

}
