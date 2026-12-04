<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Workspace;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_core\Kernel\OgScopeFixtureTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\bb_core\Entity\BbVocabulary;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Workspace\Transfer\WorkspaceTransfer;
use Drupal\bb_core\Workspace\Transfer\WorkspaceTransferRefused;
use Drupal\og\Og;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Transferring a workspace into another one the actor owns.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class WorkspaceTransferTest extends KernelTestBase {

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
    'link', 'text', 'field', 'filter', 'og', 'bb_core',
  ];

  /**
   * The owner of both workspaces.
   */
  private UserInterface $owner;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_workspace', 'bb_team', 'bb_group', 'bb_project',
      'bb_invite', 'bb_ticket', 'bb_ticket_template', 'bb_term', 'bb_profile',
      'bb_conductor', 'bb_machine', 'bb_environment', 'bb_comment', 'bb_run',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user']);
    $this->installOgScopeFixture();
    // Uid 1 bypasses every access check, so it is never an actor here.
    $this->createUser([], 'uid1-dummy');
    $owner = $this->createUser([], 'owner');
    self::assertInstanceOf(UserInterface::class, $owner);
    $this->owner = $owner;
    $this->setCurrentUser($owner);
  }

  /**
   * A workspace as provisioning leaves it, owned by the given account.
   */
  private function provision(string $name, ?UserInterface $owner = NULL): BbWorkspaceInterface {
    $owner ??= $this->owner;
    // Provisioning runs as its owner, as the create form does.
    $this->setCurrentUser($owner);
    try {
      return $this->container->get('bb_core.workspace_provisioner')->provision($name, $owner, $name . ' crew');
    }
    finally {
      $this->setCurrentUser($this->owner);
    }
  }

  /**
   * Creates and saves an entity.
   *
   * @param string $type
   *   The entity type ID.
   * @param array<string, mixed> $values
   *   The field values.
   */
  private function make(string $type, array $values): ContentEntityInterface {
    $entity = $this->container->get('entity_type.manager')->getStorage($type)->create($values);
    assert($entity instanceof ContentEntityInterface);
    $entity->save();
    return $entity;
  }

  /**
   * The transfer service.
   */
  private function transfer(): WorkspaceTransfer {
    $service = $this->container->get('bb_core.workspace_transfer');
    self::assertInstanceOf(WorkspaceTransfer::class, $service);
    return $service;
  }

  /**
   * Runs a transfer that must be refused and returns the refusal message.
   */
  private function refusal(BbWorkspaceInterface $source, BbWorkspaceInterface $target, UserInterface $actor): string {
    try {
      $this->transfer()->transfer($source, $target, $actor);
    }
    catch (WorkspaceTransferRefused $refused) {
      return $refused->getMessage();
    }
    self::fail('The transfer was not refused.');
  }

  /**
   * A workspace cannot be transferred into itself.
   */
  public function testRefusesSameWorkspace(): void {
    $source = $this->provision('Source');
    $this->assertNotSame([], $this->transfer()->preview($source, $source, $this->owner)->refusals());
    $this->assertStringContainsString('into itself', $this->refusal($source, $source, $this->owner));
  }

  /**
   * The actor must own both workspaces.
   */
  public function testRefusesNonOwnerOfEither(): void {
    $other = $this->createUser([], 'other');
    self::assertInstanceOf(UserInterface::class, $other);
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $foreign = $this->provision('Foreign', $other);

    $this->assertStringContainsString('own both', $this->refusal($source, $foreign, $this->owner));
    $this->assertStringContainsString('own both', $this->refusal($foreign, $target, $this->owner));
    $this->assertStringContainsString('own both', $this->refusal($source, $target, $other));
  }

  /**
   * A project name already in the target refuses and is named.
   */
  public function testRefusesProjectNameInTarget(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $sourceGroup = $this->make('bb_group', ['name' => 'Clients', 'workspace_id' => $source->id()]);
    $targetGroup = $this->make('bb_group', ['name' => 'Internal', 'workspace_id' => $target->id()]);
    $this->make('bb_project', ['name' => 'Shop', 'group_id' => $sourceGroup->id()]);
    $this->make('bb_project', ['name' => 'shop', 'group_id' => $targetGroup->id()]);

    $this->assertStringContainsString('Shop', $this->refusal($source, $target, $this->owner));
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_group');
    $storage->resetCache();
    $this->assertSame((int) $source->id(), (int) $storage->load($sourceGroup->id())?->get('workspace_id')->target_id);
  }

  /**
   * Loads an entity fresh from storage.
   */
  private function reload(string $type, int|string $id): ContentEntityInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage($type);
    $storage->resetCache([$id]);
    $entity = $storage->load($id);
    self::assertInstanceOf(ContentEntityInterface::class, $entity);
    return $entity;
  }

  /**
   * The workspace id an entity's workspace_id holds, read fresh.
   */
  private function workspaceOf(ContentEntityInterface $entity): int {
    return (int) $this->reload($entity->getEntityTypeId(), $entity->id())->get('workspace_id')->target_id;
  }

  /**
   * Creates a term.
   */
  private function term(BbWorkspaceInterface $workspace, string $vid, string $name): ContentEntityInterface {
    if (BbVocabulary::load($vid) === NULL) {
      BbVocabulary::create(['id' => $vid, 'label' => $vid])->save();
    }
    return $this->make('bb_term', ['vid' => $vid, 'name' => $name, 'workspace_id' => $workspace->id()]);
  }

  /**
   * Term ids an entity references through a field, read fresh.
   *
   * @return list<int>
   *   The ids, sorted.
   */
  private function termIds(ContentEntityInterface $entity, string $field): array {
    $ids = array_map('intval', array_column($this->reload($entity->getEntityTypeId(), $entity->id())->get($field)->getValue(), 'target_id'));
    sort($ids);
    return $ids;
  }

  /**
   * Groups, teams, projects, tickets, invites and templates move; terms remap.
   */
  public function testMovesStructureAndReusesTerms(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $targetFeature = $this->term($target, 'type', 'Feature');
    $targetUrgent = $this->term($target, 'label', 'Urgent');
    $feature = $this->term($source, 'type', 'feature');
    $matt = $this->term($source, 'recipe', 'matt');
    $urgent = $this->term($source, 'label', 'URGENT');
    $backend = $this->term($source, 'label', 'Backend');

    $group = $this->make('bb_group', ['name' => 'Clients', 'workspace_id' => $source->id()]);
    $shop = $this->make('bb_project', ['name' => 'Shop', 'group_id' => $group->id()]);
    $blog = $this->make('bb_project', ['name' => 'Blog', 'group_id' => $group->id()]);
    // Equal to the target's first team: moves, with a warning.
    $team = $this->make('bb_team', ['name' => 'Target crew', 'workspace_id' => $source->id()]);
    $ticket = $this->make('bb_ticket', [
      'title' => 'One',
      'workflow' => 'bb_work',
      'project_id' => $shop->id(),
      'ticket_type' => $feature->id(),
      'recipe' => $matt->id(),
      'labels' => [$urgent->id(), $backend->id()],
    ]);
    $other = $this->make('bb_ticket', [
      'title' => 'Two',
      'workflow' => 'bb_work',
      'project_id' => $blog->id(),
      'labels' => [$urgent->id()],
    ]);
    $template = $this->make('bb_ticket_template', [
      'name' => 'Tpl',
      'workspace_id' => $source->id(),
      'ticket_type' => $feature->id(),
      'labels' => [$urgent->id(), $targetUrgent->id()],
    ]);
    $invite = $this->make('bb_invite', ['email' => 'new@example.com', 'workspace_id' => $source->id()]);

    $preview = $this->transfer()->preview($source, $target, $this->owner);
    $this->assertSame([], $preview->refusals());
    $this->assertSame(2, $preview->counts()['Projects']);
    $this->assertStringContainsString('Target crew', implode(' ', $preview->warnings()));

    $this->transfer()->transfer($source, $target, $this->owner);

    foreach ([$group, $team, $backend, $matt, $template, $invite] as $moved) {
      $this->assertSame((int) $target->id(), $this->workspaceOf($moved), $moved->getEntityTypeId() . ' moved');
    }
    $this->assertSame([(int) $targetFeature->id()], $this->termIds($ticket, 'ticket_type'));
    $this->assertSame([(int) $matt->id()], $this->termIds($ticket, 'recipe'));
    $this->assertSame([(int) $targetUrgent->id(), (int) $backend->id()], $this->termIds($ticket, 'labels'));
    $this->assertSame([(int) $targetUrgent->id()], $this->termIds($other, 'labels'));
    $this->assertSame([(int) $targetFeature->id()], $this->termIds($template, 'ticket_type'));
    $this->assertSame([(int) $targetUrgent->id()], $this->termIds($template, 'labels'), 'Label rows are not duplicated.');
    // Matched source terms stay behind, unused.
    $this->assertSame((int) $source->id(), $this->workspaceOf($urgent));

    foreach ([$ticket, $other, $template] as $entity) {
      $reloaded = $this->reload($entity->getEntityTypeId(), $entity->id());
      foreach ($reloaded->validate() as $violation) {
        $this->assertNotContains($violation->getPropertyPath(), ['labels', 'ticket_type', 'recipe'], (string) $violation->getMessage());
      }
    }
    $names = $this->container->get('database')->query("SELECT vid, LOWER(name) FROM {bb_term} WHERE workspace_id = :id", [':id' => $target->id()])->fetchAll(\PDO::FETCH_NUM);
    $this->assertSame(count($names), count(array_unique(array_map(fn($row) => implode(':', $row), $names))), 'No duplicate target terms.');
  }

  /**
   * Members join the target with their rank; a higher target rank wins.
   */
  public function testMergesMembersByRank(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $people = [];
    foreach (['joiner', 'raised', 'kept'] as $name) {
      $account = $this->createUser([], $name);
      self::assertInstanceOf(UserInterface::class, $account);
      $people[$name] = $account;
    }
    $this->addMembership($source, $people['joiner'], ['contributor']);
    $this->addMembership($source, $people['raised'], ['lead']);
    $this->addMembership($target, $people['raised'], ['guest']);
    $this->addMembership($source, $people['kept'], ['guest']);
    $this->addMembership($target, $people['kept'], ['contributor']);
    $profiles = $this->container->get('entity_type.manager')->getStorage('bb_profile');
    $profiles->delete($profiles->loadByProperties(['uid' => $people['joiner']->id()]));
    $profiles->delete($profiles->loadByProperties(['uid' => $people['raised']->id()]));
    $moved = $this->make('bb_profile', ['uid' => $people['joiner']->id(), 'workspace_id' => $source->id(), 'position' => 'Developer']);
    $dropped = $this->make('bb_profile', ['uid' => $people['raised']->id(), 'workspace_id' => $source->id(), 'position' => 'Old']);
    $kept = $this->make('bb_profile', ['uid' => $people['raised']->id(), 'workspace_id' => $target->id(), 'position' => 'New']);

    $this->transfer()->transfer($source, $target, $this->owner);
    $this->container->get('cache.static')->deleteAll();

    $rank = function (UserInterface $account) use ($target): array {
      $membership = Og::getMembership($target, $account);
      self::assertNotNull($membership, $account->getAccountName() . ' is a member of the target');
      return $membership->getRolesIds();
    };
    $this->assertContains('bb_workspace-bb_workspace-contributor', $rank($people['joiner']));
    $this->assertContains('bb_workspace-bb_workspace-lead', $rank($people['raised']));
    $this->assertNotContains('bb_workspace-bb_workspace-guest', $rank($people['raised']));
    $this->assertContains('bb_workspace-bb_workspace-contributor', $rank($people['kept']));
    $this->assertNotContains('bb_workspace-bb_workspace-guest', $rank($people['kept']));
    $this->assertContains('bb_workspace-bb_workspace-lead', $rank($this->owner));

    $this->assertSame((int) $target->id(), $this->workspaceOf($moved));
    $profiles->resetCache();
    $this->assertNull($profiles->load($dropped->id()));
    $this->assertSame('New', (string) $this->reload('bb_profile', $kept->id())->get('position')->value);
  }

}
