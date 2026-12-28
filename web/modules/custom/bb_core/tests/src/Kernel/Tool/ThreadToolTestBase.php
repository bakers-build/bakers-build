<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbThread;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;

/**
 * A runner of the actor, with threads on it.
 */
abstract class ThreadToolTestBase extends BakersToolTestBase {

  /**
   * The actor's runner in the actor's project.
   */
  protected BbConductorInterface $runner;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_machine');
    $this->config('user.role.skill_user')->set('permissions', [
      ...$this->config('user.role.skill_user')->get('permissions'), 'view bb_conductor',
    ])->save();
    $runner = $this->container->get('entity_type.manager')->getStorage('bb_conductor')->create([
      'conductor_id' => 'runner',
      'label' => 'My runner',
      'owner_user_id' => $this->actor->id(),
      'status' => 'online',
      'project_id' => $this->project->id(),
    ]);
    assert($runner instanceof BbConductorInterface);
    $runner->save();
    $this->runner = $runner;
  }

  /**
   * Creates a thread of the actor in the given state, about a ticket if given.
   */
  protected function thread(string $title, string $state = 'new', ?BbTicketInterface $ticket = NULL): BbThread {
    $thread = BbThread::create([
      'title' => $title,
      'state' => $state,
      'project_id' => $this->project->id(),
      'ticket_id' => $ticket?->id(),
      'conductor_id' => $this->runner->id(),
      'owner_user_id' => $this->actor->id(),
    ]);
    $thread->save();
    return $thread;
  }

  /**
   * Acts as another member of the project's team, or as an outsider.
   */
  protected function actAs(string $name, bool $member): UserInterface {
    $account = $this->account($name, ['skill_user']);
    if ($member) {
      $this->addMembership($this->workspace, $account, ['lead']);
      foreach ($this->container->get('entity_type.manager')->getStorage('bb_team')->loadByProperties(['name' => 'tool-team']) as $team) {
        $this->addMembership($team, $account);
      }
    }
    $this->container->get('current_user')->setAccount($account);
    return $account;
  }

  /**
   * Gives the account the site-wide administrator permission.
   */
  protected function makeAdministrator(UserInterface $account): void {
    Role::create(['id' => 'administrator', 'label' => 'Administrator'])->grantPermission('administer bakers')->save();
    $account->addRole('administrator')->save();
    self::assertTrue($account->hasPermission('administer bakers'));
  }

  /**
   * Asserts that an unreadable thread is reported like an unknown one.
   */
  protected function assertUnreadable(string $tool, BbThread $thread): void {
    foreach ([(string) $thread->uuid(), '00000000-0000-4000-8000-000000000000', 'no-uuid'] as $input) {
      $this->assertFailure($this->runTool($tool, ['thread' => $input]), sprintf('Thread %s does not exist or is not readable.', $input));
    }
  }

}
