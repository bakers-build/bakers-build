<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A project milestone: its access, its name and date, and tickets that use it.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class MilestoneTest extends KernelTestBase {

  use WorkspaceReadScopeTestTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'filter', 'field', 'og', 'bb_core',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installReadScopeEnvironment();
    $this->buildTwoWorkspaceWorld();
  }

  /**
   * View follows the project's view; every write follows its update.
   */
  public function testAccessFollowsTheProject(): void {
    $milestone = $this->milestone('a', 'Launch');
    $reader = $this->actor('reader', ['view bb_workspace', 'view bb_project'], 'member');
    $editor = $this->actor('editor', ['view bb_workspace', 'view bb_project', 'update any bb_project'], 'lead');
    $stranger = $this->createAccount('stranger');

    foreach ([[$reader, TRUE, FALSE], [$editor, TRUE, TRUE], [$stranger, FALSE, FALSE]] as [$account, $view, $write]) {
      $this->container->get('entity_type.manager')->getAccessControlHandler('bb_milestone')->resetCache();
      self::assertSame($view, $milestone->access('view', $account), $account->getAccountName() . ' view');
      self::assertSame($write, $milestone->access('update', $account), $account->getAccountName() . ' update');
      self::assertSame($write, $milestone->access('delete', $account), $account->getAccountName() . ' delete');
      $new = $this->container->get('entity_type.manager')->getStorage('bb_milestone')
        ->create(['name' => 'New', 'project_id' => $this->fixture('a', 'bb_project')->id()]);
      self::assertInstanceOf(ContentEntityInterface::class, $new);
      self::assertSame($write, $new->get('project_id')->access('edit', $account), $account->getAccountName() . ' create');
      $this->container->get('current_user')->setAccount($account);
      $ids = $this->container->get('entity_type.manager')->getStorage('bb_milestone')->getQuery()->accessCheck(TRUE)->execute();
      self::assertSame($view ? [(string) $milestone->id()] : [], array_values($ids), $account->getAccountName() . ' list');
    }
    self::assertFalse($milestone->get('project_id')->access('edit', $editor), 'A milestone never moves to another project.');
  }

  /**
   * A name is unique in its project only; a date is a real day or empty.
   */
  public function testNameAndDateRules(): void {
    $this->milestone('a', 'Launch');
    $this->container->get('current_user')->setAccount($this->admin());
    $errors = function (string $side, array $values): array {
      $milestone = $this->container->get('entity_type.manager')->getStorage('bb_milestone')
        ->create($values + ['project_id' => $this->fixture($side, 'bb_project')->id()]);
      assert($milestone instanceof ContentEntityInterface);
      return array_map(static fn ($violation): string => strip_tags((string) $violation->getMessage()), iterator_to_array($milestone->validate()));
    };
    self::assertSame(['A milestone named Launch already exists in this project.'], $errors('a', ['name' => 'Launch']));
    self::assertSame([], $errors('b', ['name' => 'Launch']));
    self::assertSame([], $errors('a', ['name' => 'Beta', 'date' => '2028-02-29']));
    foreach (['2027-02-29', '29.02.2028', '2028-2-9', "2028-02-29\n"] as $date) {
      self::assertContains('Enter a date as YYYY-MM-DD.', $errors('a', ['name' => 'Beta', 'date' => $date]), $date);
    }
  }

  /**
   * A ticket takes a milestone of its own project only.
   */
  public function testTicketRefusesForeignMilestone(): void {
    $this->container->get('current_user')->setAccount($this->admin());
    $ticket = $this->load('a');
    $ticket->set('milestone_id', $this->milestone('a', 'Own')->id());
    self::assertSame([], $this->violationPaths($ticket));
    $ticket->set('milestone_id', $this->milestone('b', 'Foreign')->id());
    self::assertSame(['milestone_id.0.target_id'], $this->violationPaths($ticket));
  }

  /**
   * A ticket moved to another project leaves its milestone behind.
   */
  public function testMovedTicketDropsItsMilestone(): void {
    $this->container->get('current_user')->setAccount($this->admin());
    $ticket = $this->load('a');
    $ticket->set('milestone_id', $this->milestone('a', 'Own')->id())->save();
    self::assertFalse($this->load('a')->get('milestone_id')->isEmpty());

    $ticket = $this->load('a');
    $ticket->set('project_id', $this->fixture('b', 'bb_project')->id());
    self::assertNotContains('milestone_id.0.target_id', $this->violationPaths($ticket), 'The move itself is not refused for it.');
    $ticket->save();
    self::assertTrue($this->load('a')->get('milestone_id')->isEmpty());
  }

  /**
   * A child inherits the nearest ancestor's milestone; its own wins.
   */
  public function testChildInheritsNearestMilestone(): void {
    $far = $this->milestone('a', 'Far');
    $near = $this->milestone('a', 'Near');
    $root = $this->load('a');
    $root->set('milestone_id', $far->id())->save();
    $middle = $this->child($root);
    $leaf = $this->child($middle);
    self::assertSame('Far', $leaf->getMilestone()?->label());

    $middle->set('milestone_id', $near->id())->save();
    self::assertSame('Near', $this->reloadTicket($leaf)->getMilestone()?->label());
    $leaf = $this->reloadTicket($leaf);
    $leaf->set('milestone_id', $far->id())->save();
    self::assertSame('Far', $leaf->getMilestone()?->label());
    self::assertNull($this->load('b')->getMilestone());
  }

  /**
   * A parent cycle ends the search instead of looping.
   */
  public function testParentCycleEndsTheSearch(): void {
    $root = $this->load('a');
    $child = $this->child($root);
    $root->set('parent_id', $child->id())->save();
    self::assertNull($this->reloadTicket($child)->getMilestone());
  }

  /**
   * Deleting a milestone clears it on tickets; a project takes its own along.
   */
  public function testDeleteClearsTicketsAndFollowsTheProject(): void {
    $milestone = $this->milestone('a', 'Launch');
    $ticket = $this->load('a');
    $ticket->set('milestone_id', $milestone->id())->save();
    $milestone->delete();
    self::assertTrue($this->load('a')->get('milestone_id')->isEmpty());

    $project = $this->createEntity('bb_project', [
      'name' => 'empty',
      'group_id' => $this->fixture('a', 'bb_group')->id(),
    ]);
    $kept = $this->milestone('a', 'Kept');
    $gone = $this->createEntity('bb_milestone', ['name' => 'Gone', 'project_id' => $project->id()]);
    $project->delete();
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_milestone');
    self::assertNull($storage->loadUnchanged($gone->id()));
    self::assertNotNull($storage->loadUnchanged($kept->id()));
  }

  /**
   * A stored milestone of the side's project.
   */
  private function milestone(string $side, string $name): ContentEntityInterface {
    return $this->createEntity('bb_milestone', [
      'name' => $name,
      'project_id' => $this->fixture($side, 'bb_project')->id(),
    ]);
  }

  /**
   * An account seated on side a's workspace and team.
   *
   * @param string $name
   *   The account name.
   * @param array<string> $permissions
   *   Its site permissions.
   * @param string $rank
   *   Its workspace role.
   */
  private function actor(string $name, array $permissions, string $rank): UserInterface {
    $account = $this->createAccount($name, $permissions);
    $this->addMembership($this->fixture('a', 'bb_workspace'), $account, [$rank]);
    $this->addMembership($this->fixture('a', 'bb_team'), $account, []);
    return $account;
  }

  /**
   * An account past the read scope, for tests that are not about access.
   */
  private function admin(): UserInterface {
    return $this->createAccount('admin', ['administer bakers', 'view bb_ticket', 'view bb_project']);
  }

  /**
   * The side's ticket as stored.
   */
  private function load(string $side): BbTicketInterface {
    $ticket = $this->fixture($side, 'bb_ticket');
    assert($ticket instanceof BbTicketInterface);
    return $this->reloadTicket($ticket);
  }

  /**
   * The ticket as stored, with no cached parents.
   */
  private function reloadTicket(BbTicketInterface $ticket): BbTicketInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_ticket');
    $storage->resetCache();
    $stored = $storage->load($ticket->id());
    assert($stored instanceof BbTicketInterface);
    return $stored;
  }

  /**
   * A sub-ticket of the given ticket.
   */
  private function child(BbTicketInterface $parent): BbTicketInterface {
    $child = $this->createEntity('bb_ticket', [
      'title' => 'child',
      'workflow' => 'bb_work',
      'project_id' => $parent->getProjectId(),
      'parent_id' => $parent->id(),
    ]);
    assert($child instanceof BbTicketInterface);
    return $child;
  }

  /**
   * The property paths a validation run reported.
   *
   * @return array<string>
   *   One path per violation.
   */
  private function violationPaths(BbTicketInterface $ticket): array {
    return array_map(static fn ($violation): string => $violation->getPropertyPath(), iterator_to_array($ticket->validate()));
  }

}
