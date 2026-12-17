<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel\Tool;

use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\bb_api_key\ServiceAccountProvisioner;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbTeamInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\bb_core\Kernel\Tool\BakersToolTestBase;
use Drupal\user\UserInterface;

/**
 * A provisioner service account, its own team and the teams it must not reach.
 */
abstract class ProvisionerToolTestBase extends BakersToolTestBase {

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og', 'link', 'text', 'filter', 'bb_core', 'tool',
    'serialization', 'consumers', 'simple_oauth', 'views', 'bb_api_key',
  ];

  /**
   * A human lead of the workspace: its administrator.
   */
  protected UserInterface $lead;

  /**
   * A flagged service account of the workspace.
   */
  protected UserInterface $provisioner;

  /**
   * A team the provisioner owns.
   */
  protected BbTeamInterface $ownTeam;

  /**
   * A team of the same workspace the lead owns ("North Crew").
   */
  protected BbTeamInterface $foreignTeam;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('consumer');
    $this->installEntitySchema('oauth2_token');
    $this->installConfig(['bb_api_key', 'simple_oauth']);
    $this->container->get('entity_type.manager')->getStorage('oauth2_scope')->create([
      'id' => 'bb_session',
      'name' => 'bb:session',
      'grant_types' => ['client_credentials' => ['status' => TRUE]],
      'umbrella' => TRUE,
    ])->save();

    $this->lead = $this->account('lead');
    $this->addMembership($this->workspace, $this->lead, ['lead']);
    $this->setCurrentUser($this->lead);
    $home = $this->team('Provisioning home', $this->lead);
    $this->foreignTeam = $this->team('North Crew', $this->lead);
    $this->provisioner = $this->serviceAccount('krew', $home, TRUE);

    $this->setCurrentUser($this->provisioner);
    $this->ownTeam = $this->team('Own crew', $this->provisioner);
  }

  /**
   * The service-account manager.
   */
  protected function manager(): ServiceAccountManager {
    return $this->container->get(ServiceAccountManager::class);
  }

  /**
   * The provisioner rule.
   */
  protected function provisioner(): ServiceAccountProvisioner {
    return $this->container->get(ServiceAccountProvisioner::class);
  }

  /**
   * Makes the account the current user.
   */
  protected function setCurrentUser(AccountInterface $account): void {
    $this->container->get('current_user')->setAccount($account);
  }

  /**
   * Creates a team in the workspace, owned by the given account.
   */
  protected function team(string $name, UserInterface $owner, ?BbWorkspaceInterface $workspace = NULL): BbTeamInterface {
    $team = $this->container->get('entity_type.manager')->getStorage('bb_team')->create([
      'name' => $name,
      'workspace_id' => ($workspace ?? $this->workspace)->id(),
      'owner_user_id' => $owner->id(),
    ]);
    assert($team instanceof BbTeamInterface);
    $team->save();
    Cache::invalidateTags(['og_membership_list']);
    return $team;
  }

  /**
   * Creates a team the lead owns in a new workspace, out of the provisioner's.
   */
  protected function otherWorkspaceTeam(): BbTeamInterface {
    $current = $this->container->get('current_user')->getAccount();
    $this->setCurrentUser($this->lead);
    $south = $this->container->get('entity_type.manager')->getStorage('bb_workspace')->create([
      'name' => 'Southside',
      'slug' => 'southside',
      'owner_user_id' => $this->lead->id(),
    ]);
    assert($south instanceof BbWorkspaceInterface);
    $south->save();
    $team = $this->team('South crew', $this->lead, $south);
    $this->setCurrentUser($current);
    return $team;
  }

  /**
   * Creates a project in a new group of the workspace, for the given team.
   */
  protected function project(string $key, ?BbTeamInterface $team, ?BbWorkspaceInterface $workspace = NULL): BbProjectInterface {
    $etm = $this->container->get('entity_type.manager');
    $group = $etm->getStorage('bb_group')->create([
      'name' => $key . ' group',
      'workspace_id' => ($workspace ?? $this->workspace)->id(),
    ]);
    $group->save();
    $project = $etm->getStorage('bb_project')->create([
      'name' => $key,
      'key' => $key,
      'group_id' => $group->id(),
      'owner_user_id' => $this->lead->id(),
      'teams' => $team === NULL ? [] : [$team->id()],
    ]);
    assert($project instanceof BbProjectInterface);
    $project->save();
    return $project;
  }

  /**
   * Creates a contributor service account as the lead, the admin form's path.
   */
  protected function serviceAccount(string $name, BbTeamInterface $team, bool $provisioner = FALSE): UserInterface {
    $workspace = $this->workspace;
    assert($workspace instanceof BbWorkspaceInterface);
    $current = $this->container->get('current_user')->getAccount();
    $this->setCurrentUser($this->lead);
    $user = $this->manager()->create($workspace, $team, $name, 'contributor', 'member', $this->expiry(), $this->lead, '', $provisioner)['user'];
    $this->setCurrentUser($current);
    Cache::invalidateTags(['og_membership_list']);
    return $user;
  }

  /**
   * A valid key expiry date, 30 days out.
   */
  protected function expiry(): string {
    return gmdate('Y-m-d', $this->container->get('datetime.time')->getCurrentTime() + 30 * 86400);
  }

  /**
   * The stored user with this UUID.
   */
  protected function userByUuid(string $uuid): UserInterface {
    $users = $this->container->get('entity_type.manager')->getStorage('user')->loadByProperties(['uuid' => $uuid]);
    $user = reset($users);
    self::assertInstanceOf(UserInterface::class, $user);
    return $user;
  }

  /**
   * The service accounts the given account created.
   *
   * @return array<int|string>
   *   User ids.
   */
  protected function createdBy(UserInterface $account): array {
    return array_values($this->container->get('entity_type.manager')->getStorage('user')->getQuery()
      ->accessCheck(FALSE)
      ->condition('bb_service_creator', $account->id())
      ->execute());
  }

}
