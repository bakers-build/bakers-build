<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_webhook\Kernel;

use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\bb_core\Access\BbGroupScopedAccount;
use Drupal\bb_core\Entity\BbGroupInterface;
use Drupal\bb_core\Entity\BbTeamInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Tests\bb_api_key\Traits\RealOAuthTokenTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A provisioner service account manages the webhooks of groups it owns.
 *
 * Service accounts act with real access tokens, minted with their keys and
 * authenticated as on a real request: a managed key's token is its plain
 * account, holding its rank's permissions, not the bb:session ceiling.
 */
#[Group('bb_webhook')]
#[RunTestsInSeparateProcesses]
final class WebhookProvisionerTest extends WebhookJsonApiTestBase {

  use RealOAuthTokenTrait;

  /**
   * A flagged service account of workspace a.
   */
  private UserInterface $provisioner;

  /**
   * The provisioner's access token, minted with its key.
   */
  private string $token;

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
    $this->enableRealTokenSigning();
    [$this->provisioner, $this->token] = $this->serviceAccount('krew', TRUE);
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
    $token = $this->token;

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
   * A lead's grant lets it manage the webhooks of a group it does not own.
   */
  public function testManagesWebhookOfGrantedGroup(): void {
    $group = $this->fixture('a', 'bb_group');
    $group->set('webhook_provisioners', [$this->provisioner->id()])->save();
    $leadsHook = $this->newWebhook('a', ['group_id' => $group->id()]);
    $leadsHook->save();
    $token = $this->token;

    [, $document] = $this->jsonApi('GET', self::PATH, $token);
    self::assertSame([$leadsHook->uuid()], array_column($document['data'] ?? [], 'id'));

    [$status, $document] = $this->jsonApi('POST', self::PATH, $token, $this->document([
      'workspace_id' => $this->fixture('a', 'bb_workspace'),
      'group_id' => $group,
    ], str_repeat('k', 64)));
    self::assertSame(201, $status, (string) json_encode($document['errors'] ?? []));
    self::assertArrayNotHasKey('secret', $document['data']['attributes']);

    $path = self::PATH . '/' . $leadsHook->uuid();
    [$status, $document] = $this->jsonApi('PATCH', $path, $token, $this->patchDocument((string) $leadsHook->uuid(), [
      'url' => 'https://hooks.example.com/krew',
      'secret' => str_repeat('r', 64),
    ]));
    self::assertSame(200, $status, (string) json_encode($document['errors'] ?? []));
    self::assertArrayNotHasKey('secret', $document['data']['attributes']);
    $stored = $this->reload((string) $leadsHook->uuid());
    self::assertSame(str_repeat('r', 64), $stored->getSecret());

    [$status] = $this->jsonApi('DELETE', $path, $token);
    self::assertSame(204, $status);
  }

  /**
   * Taking the grant away, or disabling the provisioner, refuses it again.
   */
  public function testRevokedOrDisabledGrantIsRefused(): void {
    $group = $this->fixture('a', 'bb_group');
    self::assertInstanceOf(BbGroupInterface::class, $group);
    $group->set('webhook_provisioners', [$this->provisioner->id()])->save();
    $webhook = $this->newWebhook('a', ['group_id' => $group->id()]);
    $webhook->save();
    $path = self::PATH . '/' . $webhook->uuid();
    [, $document] = $this->jsonApi('GET', self::PATH, $this->token);
    self::assertSame([$webhook->uuid()], array_column($document['data'] ?? [], 'id'), 'granted');

    $group->set('webhook_provisioners', [])->save();
    $this->assertRefused($path, (string) $webhook->uuid(), $group, 'revoked');

    $group->set('webhook_provisioners', [$this->provisioner->id()])->save();
    // Blocked alone, keys kept: the rule must refuse an inactive account.
    $this->provisioner->block()->setSyncing(TRUE)->save();
    $this->assertRefused($path, (string) $webhook->uuid(), $group, 'disabled');
  }

  /**
   * The provisioner neither lists, reads, updates nor creates the webhook.
   */
  private function assertRefused(string $path, string $uuid, BbGroupInterface $group, string $case): void {
    // Each real request starts with empty entity and access caches.
    $this->container->get('entity.memory_cache')->deleteAll();
    $this->container->get('entity_type.manager')->getAccessControlHandler('bb_webhook')->resetCache();
    [, $document] = $this->jsonApi('GET', self::PATH, $this->token);
    self::assertSame([], array_column($document['data'] ?? [], 'id'), "$case: listed");
    [$status] = $this->jsonApi('GET', $path, $this->token);
    self::assertContains($status, [401, 403], "$case: GET");
    [$status] = $this->jsonApi('PATCH', $path, $this->token, $this->patchDocument($uuid, ['name' => 'taken']));
    self::assertContains($status, [401, 403], "$case: PATCH");
    [$status] = $this->jsonApi('POST', self::PATH, $this->token, $this->document([
      'workspace_id' => $this->fixture('a', 'bb_workspace'),
      'group_id' => $group,
    ]));
    self::assertContains($status, [401, 403, 422], "$case: POST");
  }

  /**
   * Creating a webhook anywhere but on its own group fails validation.
   *
   * Owning a group passes create access, so the create fence or the scope
   * validation refuses the row with 422.
   */
  public function testCannotCreateOutsideOwnGroups(): void {
    $token = $this->token;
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
   * A ticket change in its group queues a delivery to the webhook it created.
   */
  public function testOwnGroupWebhookReceivesItsTickets(): void {
    [$status, $document] = $this->jsonApi('POST', self::PATH, $this->token, $this->document([
      'workspace_id' => $this->fixture('a', 'bb_workspace'),
      'group_id' => $this->ownGroup,
    ]));
    self::assertSame(201, $status, (string) json_encode($document['errors'] ?? []));
    $webhook = $this->reload($document['data']['id']);
    $project = $this->createEntity('bb_project', [
      'name' => 'Provisioned project',
      'group_id' => $this->ownGroup->id(),
      'teams' => [$this->fixture('a', 'bb_team')->id()],
      'owner_user_id' => $this->leads['a']->id(),
    ]);
    $ticket = $this->createEntity('bb_ticket', [
      'identifier' => 'T-P',
      'title' => 'Provisioned ticket',
      'workflow' => 'bb_work',
      'project_id' => $project->id(),
      'owner_user_id' => $this->leads['a']->id(),
    ]);
    $this->queuedWebhookIds();
    $this->createEntity('bb_activity', [
      'ticket_id' => $ticket->id(),
      'kind' => 'status_changed',
      'actor' => $this->leads['a']->id(),
      'previous_state' => 'plan',
      'new_state' => 'working',
    ]);

    self::assertSame([(int) $webhook->id()], $this->queuedWebhookIds());
  }

  /**
   * Webhooks of other scopes stay out of reach and out of the listing.
   */
  public function testCannotTouchOtherWebhooks(): void {
    $token = $this->token;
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
   * A human Contributor and a plain Contributor bot with its real key both
   * fail create access (403).
   */
  public function testPlainContributorsStayDenied(): void {
    $human = $this->member('a');
    $this->addMembership($this->fixture('a', 'bb_workspace'), $human, ['contributor']);
    [$bot, $botToken] = $this->serviceAccount('plain-bot', FALSE);
    $cases = [
      'human contributor' => [$human, $human],
      'contributor bot key' => [$bot, $botToken],
    ];
    foreach ($cases as $case => [$owner, $as]) {
      $group = $this->createEntity('bb_group', [
        'name' => "$case group",
        'workspace_id' => $this->fixture('a', 'bb_workspace')->id(),
        'owner_user_id' => $owner->id(),
      ]);
      [$status] = $this->jsonApi('POST', self::PATH, $as, $this->document([
        'workspace_id' => $this->fixture('a', 'bb_workspace'),
        'group_id' => $group,
      ]));
      self::assertSame(403, $status, "$case is refused");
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
      self::assertFalse($this->provisioner->hasPermission("$operation bb_webhook"), "own account: $operation");
    }
  }

  /**
   * Creates a contributor service account of workspace a as its lead.
   *
   * @return array{0: \Drupal\user\UserInterface, 1: string}
   *   The account and an access token minted with its key.
   */
  private function serviceAccount(string $name, bool $provisioner): array {
    $workspace = $this->fixture('a', 'bb_workspace');
    $team = $this->fixture('a', 'bb_team');
    self::assertInstanceOf(BbWorkspaceInterface::class, $workspace);
    self::assertInstanceOf(BbTeamInterface::class, $team);
    $current = $this->container->get('current_user')->getAccount();
    $this->container->get('current_user')->setAccount($this->leads['a']);
    $expiry = gmdate('Y-m-d', $this->container->get('datetime.time')->getCurrentTime() + 30 * 86400);
    $issued = $this->container->get(ServiceAccountManager::class)
      ->create($workspace, $team, $name, 'contributor', 'member', $expiry, $this->leads['a'], '', $provisioner);
    $this->container->get('current_user')->setAccount($current);
    $this->container->get('cache.static')->deleteAll();
    $token = $this->mintRealAccessToken((string) $issued['consumer']->get('client_id')->value, $issued['secret']);
    return [$issued['user'], $token];
  }

  /**
   * Empties the delivery queue and returns the webhook ids it held.
   *
   * @return array<int>
   *   The webhook ids, in queue order.
   */
  private function queuedWebhookIds(): array {
    $queue = $this->container->get('queue')->get('bb_webhook_delivery');
    $ids = [];
    while (is_object($item = $queue->claimItem()) && property_exists($item, 'data')) {
      $ids[] = (int) $item->data['webhook'];
      $queue->deleteItem($item);
    }
    return $ids;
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
