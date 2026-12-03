<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_webhook\Kernel;

use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\bb_core\Access\BbGroupScopedAccount;
use Drupal\bb_core\Entity\BbGroupInterface;
use Drupal\bb_core\Entity\BbTeamInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A provisioner service account manages the webhooks of groups it owns.
 */
#[Group('bb_webhook')]
#[RunTestsInSeparateProcesses]
final class WebhookProvisionerTest extends WebhookJsonApiTestBase {

  /**
   * A flagged service account of workspace a.
   */
  private UserInterface $provisioner;

  /**
   * A group of workspace a the provisioner owns.
   */
  private BbGroupInterface $ownGroup;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['bb_api_key']);
    $this->installSessionScopes();
    $this->provisioner = $this->serviceAccount('krew', TRUE);
    $group = $this->createEntity('bb_group', [
      'name' => 'Provisioned customer',
      'workspace_id' => $this->fixture('a', 'bb_workspace')->id(),
      'owner_user_id' => $this->provisioner->id(),
    ]);
    self::assertInstanceOf(BbGroupInterface::class, $group);
    $this->ownGroup = $group;
  }

  /**
   * POST, GET, PATCH and DELETE on a webhook of its own group succeed.
   */
  public function testManagesWebhookOfOwnGroup(): void {
    $token = $this->sessionToken($this->provisioner);

    [$status, $document] = $this->jsonApi('POST', self::PATH, $token, $this->document([
      'workspace_id' => $this->fixture('a', 'bb_workspace'),
      'group_id' => $this->ownGroup,
    ], str_repeat('k', 64)));
    self::assertSame(201, $status, (string) json_encode($document['errors'] ?? []));
    $uuid = $document['data']['id'];
    $path = self::PATH . '/' . $uuid;

    [$status, $document] = $this->jsonApi('GET', $path, $token);
    self::assertSame(200, $status, (string) json_encode($document['errors'] ?? []));
    self::assertArrayNotHasKey('secret', $document['data']['attributes']);
    [, $document] = $this->jsonApi('GET', self::PATH, $token);
    self::assertSame([$uuid], array_column($document['data'] ?? [], 'id'));

    [$status, $document] = $this->jsonApi('PATCH', $path, $token, $this->patchDocument($uuid, [
      'enabled' => FALSE,
      'secret' => str_repeat('r', 64),
    ]));
    self::assertSame(200, $status, (string) json_encode($document['errors'] ?? []));
    $stored = $this->reload($uuid);
    self::assertFalse($stored->isEnabled());
    self::assertSame(str_repeat('r', 64), $stored->getSecret());

    [$status] = $this->jsonApi('DELETE', $path, $token);
    self::assertSame(204, $status);
    self::assertSame([], $this->container->get('entity_type.manager')->getStorage('bb_webhook')->loadByProperties(['uuid' => $uuid]));
  }

  /**
   * Creating a webhook anywhere but on its own group fails validation.
   *
   * The token passes create access, so the create fence or the scope
   * validation refuses the row with 422.
   */
  public function testCannotCreateOutsideOwnGroups(): void {
    $token = $this->sessionToken($this->provisioner);
    $workspace = $this->fixture('a', 'bb_workspace');
    $denied = [
      'foreign group' => ['workspace_id' => $workspace, 'group_id' => $this->fixture('a', 'bb_group')],
      'project' => ['workspace_id' => $workspace, 'project_id' => $this->fixture('a', 'bb_project')],
      'workspace' => ['workspace_id' => $workspace],
      'own group, other workspace' => [
        'workspace_id' => $this->fixture('b', 'bb_workspace'),
        'group_id' => $this->ownGroup,
      ],
    ];
    foreach ($denied as $case => $relationships) {
      [$status] = $this->jsonApi('POST', self::PATH, $token, $this->document($relationships));
      self::assertSame(422, $status, "$case is refused");
    }
    self::assertSame([], $this->queryIdsAs('bb_webhook', $this->leads['a']), 'nothing was stored');
  }

  /**
   * Webhooks of other scopes stay out of reach and out of the listing.
   */
  public function testCannotTouchOtherWebhooks(): void {
    $token = $this->sessionToken($this->provisioner);
    $own = $this->newWebhook('a', ['group_id' => $this->ownGroup->id()]);
    $own->save();
    $others = [
      'foreign group' => $this->newWebhook('a', ['group_id' => $this->fixture('a', 'bb_group')->id()]),
      'project' => $this->newWebhook('a', ['project_id' => $this->fixture('a', 'bb_project')->id()]),
      'workspace' => $this->newWebhook('a'),
    ];
    foreach ($others as $case => $webhook) {
      $webhook->save();
      $path = self::PATH . '/' . $webhook->uuid();
      [$status] = $this->jsonApi('PATCH', $path, $token, $this->patchDocument((string) $webhook->uuid(), ['name' => 'taken']));
      self::assertSame(403, $status, "$case: PATCH is refused");
      [$status] = $this->jsonApi('DELETE', $path, $token);
      self::assertSame(403, $status, "$case: DELETE is refused");
    }
    [, $document] = $this->jsonApi('GET', self::PATH, $token);
    self::assertSame([$own->uuid()], array_column($document['data'] ?? [], 'id'));

    // A lead keeps every webhook, deletion through a bb:session token included.
    [$status] = $this->jsonApi('DELETE', self::PATH . '/' . $others['workspace']->uuid(), $this->sessionToken($this->leads['a']));
    self::assertSame(204, $status);
  }

  /**
   * Without the flag, owning the group grants nothing; refusals are unchanged.
   *
   * A human Contributor fails create access (403). A bb:session token holds
   * the create ceiling, so a plain bot fails the create fence (422), as before.
   */
  public function testPlainContributorsStayDenied(): void {
    $human = $this->member('a');
    $this->addMembership($this->fixture('a', 'bb_workspace'), $human, ['contributor']);
    $bot = $this->serviceAccount('plain-bot', FALSE);
    $cases = [
      'human contributor' => [$human, $human, 403],
      'contributor bot token' => [$bot, $this->sessionToken($bot), 422],
    ];
    foreach ($cases as $case => [$owner, $account, $expected]) {
      $group = $this->createEntity('bb_group', [
        'name' => "$case group",
        'workspace_id' => $this->fixture('a', 'bb_workspace')->id(),
        'owner_user_id' => $owner->id(),
      ]);
      [$status] = $this->jsonApi('POST', self::PATH, $account, $this->document([
        'workspace_id' => $this->fixture('a', 'bb_workspace'),
        'group_id' => $group,
      ]));
      self::assertSame($expected, $status, "$case is refused");
    }
    self::assertSame([], $this->queryIdsAs('bb_webhook', $this->leads['a']), 'nothing was stored');
  }

  /**
   * The grant is no permission: the provisioner holds none of the lead's.
   */
  public function testGainsNoWebhookPermission(): void {
    $workspace = $this->fixture('a', 'bb_workspace');
    $scoped = new BbGroupScopedAccount($this->provisioner, [$workspace], $this->container->get('bb_core.rank_capability'));
    foreach (['view', 'create', 'update', 'delete'] as $operation) {
      self::assertFalse($scoped->hasPermission("$operation bb_webhook"), $operation);
    }
  }

  /**
   * Creates a contributor service account of workspace a as its lead.
   */
  private function serviceAccount(string $name, bool $provisioner): UserInterface {
    $workspace = $this->fixture('a', 'bb_workspace');
    $team = $this->fixture('a', 'bb_team');
    self::assertInstanceOf(BbWorkspaceInterface::class, $workspace);
    self::assertInstanceOf(BbTeamInterface::class, $team);
    $current = $this->container->get('current_user')->getAccount();
    $this->container->get('current_user')->setAccount($this->leads['a']);
    $expiry = gmdate('Y-m-d', $this->container->get('datetime.time')->getCurrentTime() + 30 * 86400);
    $user = $this->container->get(ServiceAccountManager::class)
      ->create($workspace, $team, $name, 'contributor', 'member', $expiry, $this->leads['a'], '', $provisioner)['user'];
    $this->container->get('current_user')->setAccount($current);
    $this->container->get('cache.static')->deleteAll();
    return $user;
  }

  /**
   * A POST document for a webhook with the given scope.
   *
   * @param array<string, \Drupal\Core\Entity\ContentEntityInterface> $relationships
   *   The scope entities, keyed by field name.
   * @param string|null $secret
   *   The secret to send, if any.
   *
   * @return array<string, mixed>
   *   The JSON:API document.
   */
  private function document(array $relationships, ?string $secret = NULL): array {
    $attributes = ['name' => 'paperclip', 'url' => 'https://hooks.example.com/paperclip', 'enabled' => TRUE];
    if ($secret !== NULL) {
      $attributes['secret'] = $secret;
    }
    return [
      'data' => [
        'type' => 'bb_webhook--bb_webhook',
        'attributes' => $attributes,
        'relationships' => array_map(
          static fn (ContentEntityInterface $target): array => [
            'data' => ['type' => $target->getEntityTypeId() . '--' . $target->bundle(), 'id' => $target->uuid()],
          ],
          $relationships,
        ),
      ],
    ];
  }

}
