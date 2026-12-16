<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A project with no team is private: only its creator reads it.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class PrivateProjectReadScopeTest extends KernelTestBase {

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
   * The permissions every actor holds, so only membership explains a result.
   *
   * @var array<string>
   */
  private const READER_PERMISSIONS = [
    'view bb_workspace', 'view bb_project', 'view bb_ticket',
  ];

  /**
   * The creator of the private project.
   */
  private UserInterface $creator;

  /**
   * The private project in workspace a.
   */
  private BbProjectInterface $private;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installReadScopeEnvironment();
    $this->buildTwoWorkspaceWorld();
    $this->creator = $this->createAccount('creator', self::READER_PERMISSIONS);
    $this->addMembership($this->fixture('a', 'bb_workspace'), $this->creator, ['member']);
    $private = $this->createEntity('bb_project', [
      'name' => 'private-a',
      'group_id' => $this->fixture('a', 'bb_group')->id(),
      'owner_user_id' => $this->creator->id(),
    ]);
    self::assertInstanceOf(BbProjectInterface::class, $private);
    $this->private = $private;
  }

  /**
   * The creator reads the private project; it is private.
   */
  public function testCreatorSeesOwnPrivateProject(): void {
    self::assertTrue($this->private->isPrivate());
    self::assertFalse($this->projectA()->isPrivate());
    self::assertContains((int) $this->private->id(), $this->queryIdsAs('bb_project', $this->creator));
  }

  /**
   * A lead, the workspace owner and a team member of the workspace do not.
   */
  public function testOthersInTheWorkspaceDoNotSeeIt(): void {
    $lead = $this->createAccount('lead', self::READER_PERMISSIONS);
    $this->addMembership($this->fixture('a', 'bb_workspace'), $lead, ['lead']);
    $contributor = $this->createAccount('contributor', self::READER_PERMISSIONS);
    $this->addMembership($this->fixture('a', 'bb_workspace'), $contributor, ['member']);
    $this->addMembership($this->fixture('a', 'bb_team'), $contributor);

    $project_a = (int) $this->projectA()->id();
    foreach (['lead' => $lead, 'contributor' => $contributor] as $who => $account) {
      $ids = $this->queryIdsAs('bb_project', $account);
      self::assertNotContains((int) $this->private->id(), $ids, "$who does not see the private project.");
      self::assertContains($project_a, $ids, "$who still sees the team project.");
    }
    // The world owner owns workspace a and is its lead through OG.
    self::assertNotContains((int) $this->private->id(), $this->queryIdsAs('bb_project', $this->worldOwner));
  }

  /**
   * The read scope's statistics set leaves out another user's private project.
   */
  public function testWorkspaceProjectIdsLeaveOutOthersPrivateProjects(): void {
    $scope = $this->container->get('bb_core.workspace_read_scope');
    $this->addMembership($this->fixture('a', 'bb_workspace'), $this->member('a'), ['member']);
    self::assertContains((int) $this->projectA()->id(), $scope->workspaceProjectIds($this->member('a')));
    self::assertContains((int) $this->private->id(), $scope->workspaceProjectIds($this->creator));
    self::assertNotContains((int) $this->private->id(), $scope->workspaceProjectIds($this->member('a')));
  }

  /**
   * Returns workspace a's team project.
   */
  private function projectA(): BbProjectInterface {
    $project = $this->fixture('a', 'bb_project');
    self::assertInstanceOf(BbProjectInterface::class, $project);
    return $project;
  }

}
