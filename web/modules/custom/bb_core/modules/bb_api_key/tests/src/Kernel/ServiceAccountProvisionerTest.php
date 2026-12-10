<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel;

use Drupal\bb_api_key\ServiceAccountProvisioner;
use Drupal\bb_core\Entity\BbGroupInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\Core\Entity\ContentEntityInterface;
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
   * Only a workspace lead edits a group's webhook grant.
   */
  public function testOnlyLeadEditsWebhookGrant(): void {
    $field = $this->leadsGroup()->get(ServiceAccountProvisioner::WEBHOOK_GRANT_FIELD);
    self::assertTrue($field->access('edit', $this->lead), 'lead');
    self::assertFalse($field->access('edit', $this->provisioner), 'provisioner');
    self::assertFalse($field->access('edit', $this->actor), 'contributor');
  }

  /**
   * The grant admits only active provisioners bound to the group's workspace.
   */
  public function testWebhookGrantAdmitsOnlyProvisionersOfTheWorkspace(): void {
    $group = $this->leadsGroup();
    $southTeam = $this->otherWorkspaceTeam();
    $south = $southTeam->get('workspace_id')->entity;
    assert($south instanceof BbWorkspaceInterface);
    $this->setCurrentUser($this->lead);
    $southProvisioner = $this->manager()->create($south, $southTeam, 'south-krew', 'contributor', 'member', $this->expiry(), $this->lead, '', TRUE)['user'];
    $cases = [
      'provisioner of the workspace' => [$this->provisioner, 0],
      'plain bot' => [$this->serviceAccount('plain', $this->foreignTeam), 1],
      'person' => [$this->actor, 1],
      'provisioner of another workspace' => [$southProvisioner, 1],
    ];
    foreach ($cases as $case => [$account, $violations]) {
      $group->set(ServiceAccountProvisioner::WEBHOOK_GRANT_FIELD, [$account->id()]);
      self::assertCount($violations, $group->validate()->getByField(ServiceAccountProvisioner::WEBHOOK_GRANT_FIELD), $case);
    }
  }

  /**
   * A lead hands everything, then one item, to another provisioner.
   */
  public function testHandOverMovesOwnershipRights(): void {
    $successor = $this->serviceAccount('krew-next', $this->foreignTeam, TRUE);
    $group = $this->groupOwnedBy($this->provisioner);
    $rule = $this->provisioner();

    $handed = $rule->handOver($this->provisioner, $successor, [], $this->lead);
    self::assertEqualsCanonicalizing([$group->uuid(), $this->ownTeam->uuid()], array_map(static fn ($item) => $item->uuid(), $handed));
    $group = $this->reloadEntity($group);
    $team = $this->reloadEntity($this->ownTeam);
    self::assertTrue($rule->managesGroupWebhooks($successor, $group), 'successor manages webhooks');
    self::assertTrue($rule->placesInTeam($successor, $team), 'successor places projects');
    self::assertFalse($rule->managesGroupWebhooks($this->provisioner, $group), 'predecessor manages webhooks');
    self::assertFalse($rule->placesInTeam($this->provisioner, $team), 'predecessor places projects');

    $rule->handOver($successor, $this->provisioner, [$group], $this->lead);
    self::assertSame((int) $this->provisioner->id(), (int) $this->reloadEntity($group)->get('owner_user_id')->target_id);
    self::assertSame((int) $successor->id(), (int) $this->reloadEntity($team)->get('owner_user_id')->target_id, 'the team stays');
  }

  /**
   * Who may hand over what, to whom: every other case is refused.
   */
  public function testHandOverRefusals(): void {
    $successor = $this->serviceAccount('krew-next', $this->foreignTeam, TRUE);
    $retired = $this->serviceAccount('krew-retired', $this->foreignTeam, TRUE);
    $retired->block()->setSyncing(TRUE)->save();
    $southTeam = $this->otherWorkspaceTeam();
    $south = $southTeam->get('workspace_id')->entity;
    assert($south instanceof BbWorkspaceInterface);
    $this->setCurrentUser($this->lead);
    $southProvisioner = $this->manager()->create($south, $southTeam, 'south-krew', 'contributor', 'member', $this->expiry(), $this->lead, '', TRUE)['user'];
    $group = $this->groupOwnedBy($this->provisioner);
    $cases = [
      'provisioner as actor' => [$successor, [], $this->provisioner],
      'contributor as actor' => [$successor, [], $this->actor],
      'plain bot' => [$this->serviceAccount('plain', $this->foreignTeam), [], $this->lead],
      'person' => [$this->actor, [], $this->lead],
      'disabled provisioner' => [$retired, [], $this->lead],
      'provisioner of another workspace' => [$southProvisioner, [], $this->lead],
      'itself' => [$this->provisioner, [], $this->lead],
      'item it does not own' => [$successor, [$this->foreignTeam], $this->lead],
      'item of another workspace' => [$successor, [$southTeam], $this->lead],
    ];
    foreach ($cases as $case => [$to, $items, $actor]) {
      try {
        $this->provisioner()->handOver($this->provisioner, $to, $items, $actor);
        self::fail("$case was handed over.");
      }
      catch (\InvalidArgumentException) {
        self::assertSame((int) $this->provisioner->id(), (int) $this->reloadEntity($group)->get('owner_user_id')->target_id, $case);
      }
    }
    // Nor can the provisioner rewrite the owner itself (JSON:API PATCH).
    self::assertFalse($group->get('owner_user_id')->access('edit', $this->provisioner));
  }

  /**
   * A group of the workspace owned by the given account.
   */
  private function groupOwnedBy(UserInterface $owner): BbGroupInterface {
    $group = $this->leadsGroup();
    $group->set('owner_user_id', $owner->id())->save();
    return $group;
  }

  /**
   * The stored entity, uncached.
   *
   * @template T of \Drupal\Core\Entity\ContentEntityInterface
   *
   * @param T $entity
   *   The entity.
   *
   * @return T
   *   Its stored copy.
   */
  private function reloadEntity(ContentEntityInterface $entity): ContentEntityInterface {
    $stored = $this->container->get('entity_type.manager')->getStorage($entity->getEntityTypeId())->loadUnchanged($entity->id());
    assert($stored instanceof ContentEntityInterface);
    return $stored;
  }

  /**
   * A group of the workspace a person owns, granting nothing yet.
   */
  private function leadsGroup(): BbGroupInterface {
    $group = $this->container->get('entity_type.manager')->getStorage('bb_group')->create([
      'name' => 'Person-made group',
      'workspace_id' => $this->workspace->id(),
      'owner_user_id' => $this->lead->id(),
    ]);
    assert($group instanceof BbGroupInterface);
    $group->save();
    return $group;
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
