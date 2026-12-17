<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Only the creator opens a private project and its tickets.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class PrivateProjectAccessTest extends KernelTestBase {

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
   * The creator of the private project, a contributor of workspace a.
   */
  private UserInterface $creator;

  /**
   * The private project.
   */
  private ContentEntityInterface $project;

  /**
   * A ticket in the private project.
   */
  private ContentEntityInterface $ticket;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installReadScopeEnvironment();
    $this->buildTwoWorkspaceWorld();
    $this->creator = $this->createAccount('creator');
    $this->addMembership($this->fixture('a', 'bb_workspace'), $this->creator, ['contributor']);
    $this->project = $this->createEntity('bb_project', [
      'name' => 'private-a',
      'group_id' => $this->fixture('a', 'bb_group')->id(),
      'owner_user_id' => $this->creator->id(),
    ]);
    $this->ticket = $this->createEntity('bb_ticket', [
      'identifier' => 'P-1',
      'title' => 'private ticket',
      'workflow' => 'bb_work',
      'project_id' => $this->project->id(),
      'owner_user_id' => $this->creator->id(),
    ]);
  }

  /**
   * The creator views and edits the project and works its ticket.
   */
  public function testCreatorWorksInIt(): void {
    self::assertTrue($this->project->access('view', $this->creator));
    self::assertTrue($this->project->access('update', $this->creator));
    self::assertTrue($this->ticket->access('view', $this->creator));
    self::assertTrue($this->ticket->access('update', $this->creator));
  }

  /**
   * Lead, workspace owner and a team contributor are refused every operation.
   */
  public function testOthersAreRefused(): void {
    $lead = $this->createAccount('lead');
    $this->addMembership($this->fixture('a', 'bb_workspace'), $lead, ['lead']);
    $contributor = $this->createAccount('contributor');
    $this->addMembership($this->fixture('a', 'bb_workspace'), $contributor, ['contributor']);
    $this->addMembership($this->fixture('a', 'bb_team'), $contributor);
    $outsider = $this->createAccount('outsider');
    $this->addMembership($this->fixture('b', 'bb_workspace'), $outsider, ['lead']);

    $accounts = [
      'lead' => $lead,
      'workspace owner' => $this->worldOwner,
      'contributor' => $contributor,
      'other workspace' => $outsider,
    ];
    foreach ($accounts as $who => $account) {
      foreach (['project' => $this->project, 'ticket' => $this->ticket] as $what => $entity) {
        foreach (['view', 'update', 'delete'] as $operation) {
          $this->resetAccessCaches();
          self::assertFalse($entity->access($operation, $account), "$who may not $operation the private $what.");
        }
      }
    }
    // The fixture really grants these accounts access elsewhere.
    $this->resetAccessCaches();
    self::assertTrue($this->fixture('a', 'bb_project')->access('view', $lead));
  }

  /**
   * The site-wide `administer bakers` bypass still applies.
   */
  public function testAdministratorBypasses(): void {
    $admin = $this->createAccount('admin', ['administer bakers']);
    self::assertTrue($this->project->access('view', $admin));
    self::assertTrue($this->ticket->access('view', $admin));
  }

  /**
   * Drops the per-entity access caches between accounts and operations.
   */
  private function resetAccessCaches(): void {
    $manager = $this->container->get('entity_type.manager');
    $manager->getAccessControlHandler('bb_project')->resetCache();
    $manager->getAccessControlHandler('bb_ticket')->resetCache();
  }

}
