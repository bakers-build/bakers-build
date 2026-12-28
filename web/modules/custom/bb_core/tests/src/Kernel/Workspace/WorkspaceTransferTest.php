<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Workspace;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\bb_core\Entity\BbVocabulary;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Workspace\Transfer\WorkspaceTransferRefused;
use Drupal\og\Og;
use Drupal\og\OgMembershipInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Transferring a workspace into another one the actor owns.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class WorkspaceTransferTest extends KernelTestBase {

  use WorkspaceTransferFixtureTrait;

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installTransferFixture();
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
    $other = $this->account('other');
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
    $this->assertSame((int) $source->id(), $this->workspaceOf($sourceGroup));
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
    $conductor = $this->make('bb_conductor', ['label' => 'C', 'project_id' => $shop->id()]);
    $thread = $this->make('bb_thread', [
      'title' => 'Ask',
      'project_id' => $shop->id(),
      'conductor_id' => $conductor->id(),
      'labels' => [$urgent->id(), $backend->id()],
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
    $this->assertSame([(int) $targetUrgent->id(), (int) $backend->id()], $this->termIds($thread, 'labels'));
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
    $names = $this->container->get('database')
      ->query("SELECT vid, LOWER(name) FROM {bb_term} WHERE workspace_id = :id", [':id' => $target->id()])
      ->fetchAll(FetchAs::List);
    $keys = array_map(fn($row) => implode(':', $row), $names);
    $this->assertCount(count($keys), array_unique($keys), 'No duplicate target terms.');
  }

  /**
   * A started thread ends when its label would get another name in the target.
   */
  public function testLabelOfAnotherNameEndsStartedThreads(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $sonnet = $this->term($source, 'label', 'agent:sonnet');
    $box = $this->term($source, 'label', 'runtime:box');
    // A rename keeps the key, so both workspaces' terms match by it.
    $this->term($target, 'label', 'agent:sonnet')->set('name', 'agent:opus')->save();
    $this->term($target, 'label', 'runtime:box');
    $group = $this->make('bb_group', ['name' => 'Clients', 'workspace_id' => $source->id()]);
    $shop = $this->make('bb_project', ['name' => 'Shop', 'group_id' => $group->id()]);
    $conductor = $this->make('bb_conductor', ['label' => 'C', 'project_id' => $shop->id()]);
    $thread = fn (string $state, ContentEntityInterface $label) => $this->make('bb_thread', [
      'title' => $state,
      'state' => $state,
      'project_id' => $shop->id(),
      'conductor_id' => $conductor->id(),
      'labels' => [$label->id()],
    ]);
    $threads = [
      'waiting' => $thread('waiting', $sonnet),
      'claimed' => $thread('running', $sonnet),
      'running' => $thread('running', $sonnet),
      'same name' => $thread('waiting', $box),
    ];
    foreach (['claimed', 'running'] as $state) {
      $this->make('bb_run', ['type' => 'thread', 'thread_id' => $threads[$state]->id(), 'state' => $state]);
    }

    $this->transfer()->transfer($source, $target, $this->owner);

    $states = array_map(fn (ContentEntityInterface $thread): string => (string) $this->reload('bb_thread', $thread->id())->get('state')->value, $threads);
    $this->assertSame(['waiting' => 'ended', 'claimed' => 'ended', 'running' => 'running', 'same name' => 'waiting'], $states);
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
    $profile = fn(UserInterface $account, BbWorkspaceInterface $workspace, string $position) => $this->make('bb_profile', [
      'uid' => $account->id(),
      'workspace_id' => $workspace->id(),
      'position' => $position,
    ]);
    $moved = $profile($people['joiner'], $source, 'Developer');
    $dropped = $profile($people['raised'], $source, 'Old');
    $kept = $profile($people['raised'], $target, 'New');

    $this->transfer()->transfer($source, $target, $this->owner);
    Cache::invalidateTags(['og_membership_list']);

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

  /**
   * A pending target seat becomes active; a blocked one stays and is named.
   */
  public function testPendingSeatActivatesAndBlockedSeatIsNamed(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $pending = $this->account('pending');
    $blocked = $this->account('blocked');
    $this->addMembership($source, $pending, ['contributor']);
    $this->addMembership($source, $blocked, ['contributor']);
    $this->addMembership($target, $pending)->setState(OgMembershipInterface::STATE_PENDING)->save();
    $this->addMembership($target, $blocked)->setState(OgMembershipInterface::STATE_BLOCKED)->save();

    $this->assertStringContainsString('blocked', implode(' ', $this->transfer()->preview($source, $target, $this->owner)->warnings()));
    $this->transfer()->transfer($source, $target, $this->owner);
    Cache::invalidateTags(['og_membership_list']);

    $seat = Og::getMembership($target, $pending, OgMembershipInterface::ALL_STATES);
    self::assertNotNull($seat);
    $this->assertSame(OgMembershipInterface::STATE_ACTIVE, $seat->getState());
    $this->assertContains('bb_workspace-bb_workspace-contributor', $seat->getRolesIds());
    $this->assertSame(OgMembershipInterface::STATE_BLOCKED, Og::getMembership($target, $blocked, OgMembershipInterface::ALL_STATES)?->getState());
  }

  /**
   * Active runs keep running; the confirmation counts them, no lapsed claim.
   */
  public function testActiveRunsAreNamed(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $group = $this->make('bb_group', ['name' => 'Clients', 'workspace_id' => $source->id()]);
    $project = $this->make('bb_project', ['name' => 'Shop', 'group_id' => $group->id()]);
    $ticket = $this->make('bb_ticket', ['title' => 'T', 'workflow' => 'bb_work', 'project_id' => $project->id()]);
    $this->make('bb_run', ['ticket_id' => $ticket->id(), 'state' => 'running']);
    $this->make('bb_run', ['ticket_id' => $ticket->id(), 'state' => 'claimed', 'claim_expires_at' => 1]);

    $this->assertStringContainsString('1 active run', implode(' ', $this->transfer()->preview($source, $target, $this->owner)->warnings()));
  }

}
