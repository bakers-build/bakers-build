<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_webhook\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Webhooks through JSON:API follow the same access as the web UI.
 */
#[Group('bb_webhook')]
#[RunTestsInSeparateProcesses]
final class WebhookJsonApiTest extends WebhookJsonApiTestBase {

  /**
   * Uid 1's client_credentials token lists webhooks of its workspace.
   */
  public function testCollectionIsExposed(): void {
    $webhook = $this->newWebhook('a');
    $webhook->save();
    [$status, $document] = $this->jsonApi('GET', self::PATH, $this->uid1Token('a'));
    self::assertSame(200, $status, (string) json_encode($document['errors'] ?? []));
    self::assertSame('bb_webhook--bb_webhook', $document['data'][0]['type'] ?? NULL);
    self::assertSame([$webhook->uuid()], array_column($document['data'], 'id'));
  }

  /**
   * Uid 1 creates a group webhook and finds it by its group alone.
   */
  public function testCreateAndFilterByGroup(): void {
    $token = $this->uid1Token('a');
    $other_group = $this->createEntity('bb_group', [
      'name' => 'Other customer',
      'workspace_id' => $this->fixture('a', 'bb_workspace')->id(),
    ]);
    $this->newWebhook('a', ['group_id' => $other_group->id()])->save();
    $this->newWebhook('a')->save();

    [$status, $document] = $this->jsonApi('POST', self::PATH, $token, $this->createDocument('a', 'customer-hook'));
    self::assertSame(201, $status, (string) json_encode($document['errors'] ?? []));
    $uuid = $document['data']['id'];

    $group_uuid = $this->fixture('a', 'bb_group')->uuid();
    [$status, $document] = $this->jsonApi('GET', self::PATH, $token, NULL, ['filter' => ['group_id.id' => $group_uuid]]);
    self::assertSame(200, $status, (string) json_encode($document['errors'] ?? []));
    self::assertSame([$uuid], array_column($document['data'], 'id'), (string) json_encode($document));
  }

  /**
   * A plain http endpoint is created and stored as sent.
   */
  public function testCreateWithHttpUrl(): void {
    $document = $this->createDocument('a', 'plain-hook');
    $document['data']['attributes']['url'] = 'http://hooks.example.com/plain-hook';
    [$status, $document] = $this->jsonApi('POST', self::PATH, $this->uid1Token('a'), $document);
    self::assertSame(201, $status, (string) json_encode($document['errors'] ?? []));
    self::assertSame('http://hooks.example.com/plain-hook', $this->reload($document['data']['id'])->getUrl());
  }

  /**
   * Name, URL, secret and enabled change; the scope does not.
   */
  public function testPatchEditableAndScopeImmutable(): void {
    $token = $this->uid1Token('a');
    $webhook = $this->newWebhook('a', ['group_id' => $this->fixture('a', 'bb_group')->id()]);
    $webhook->save();
    $path = self::PATH . '/' . $webhook->uuid();

    [$status, $document] = $this->jsonApi('PATCH', $path, $token, $this->patchDocument($webhook->uuid(), [
      'name' => 'renamed',
      'url' => 'https://hooks.example.com/renamed',
      'secret' => str_repeat('s', 64),
      'enabled' => FALSE,
    ]));
    self::assertSame(200, $status, (string) json_encode($document['errors'] ?? []));
    $stored = $this->reload($webhook->uuid());
    self::assertSame('renamed', $stored->label());
    self::assertSame('https://hooks.example.com/renamed', $stored->getUrl());
    self::assertSame(str_repeat('s', 64), $stored->getSecret());
    self::assertFalse($stored->isPublished());

    $other_group = $this->createEntity('bb_group', [
      'name' => 'Other customer',
      'workspace_id' => $this->fixture('a', 'bb_workspace')->id(),
    ]);
    $scope_changes = [
      'group_id' => ['type' => 'bb_group--bb_group', 'id' => $other_group->uuid()],
      'workspace_id' => ['type' => 'bb_workspace--bb_workspace', 'id' => $this->fixture('b', 'bb_workspace')->uuid()],
      'project_id' => ['type' => 'bb_project--bb_project', 'id' => $this->fixture('a', 'bb_project')->uuid()],
    ];
    foreach ($scope_changes as $field => $target) {
      [$status] = $this->jsonApi('PATCH', $path, $token, $this->patchDocument($webhook->uuid(), [], [$field => ['data' => $target]]));
      self::assertSame(422, $status, "PATCH of $field is rejected");
    }
    self::assertSame((int) $this->fixture('a', 'bb_group')->id(), (int) $this->reload($webhook->uuid())->get('group_id')->target_id);
  }

  /**
   * A disabled webhook is read, listed, filtered and enabled again.
   */
  public function testDisabledWebhookIsReadableAndCanBeEnabled(): void {
    $webhook = $this->newWebhook('a', ['enabled' => FALSE]);
    $webhook->save();
    $path = self::PATH . '/' . $webhook->uuid();
    [$status, $document] = $this->jsonApi('GET', $path, $this->leads['a']);
    self::assertSame(200, $status, (string) json_encode($document));
    self::assertFalse($document['data']['attributes']['enabled']);
    self::assertSame(403, $this->jsonApi('GET', $path, $this->leads['b'])[0]);
    foreach ([[], ['filter' => ['enabled' => 0]]] as $query) {
      [, $document] = $this->jsonApi('GET', self::PATH, $this->leads['a'], NULL, $query);
      self::assertSame([$webhook->uuid()], array_column($document['data'], 'id'), (string) json_encode($query));
      [, $document] = $this->jsonApi('GET', self::PATH, $this->leads['b'], NULL, $query);
      self::assertSame([], $document['data'] ?? []);
    }

    [$status, $document] = $this->jsonApi('PATCH', $path, $this->leads['a'], $this->patchDocument($webhook->uuid(), ['enabled' => TRUE]));
    self::assertSame(200, $status, (string) json_encode($document));
    self::assertTrue($document['data']['attributes']['enabled']);
    self::assertTrue((bool) $this->reload($webhook->uuid())->get('enabled')->value);

    // No value is off, as it always was.
    [$status, $document] = $this->jsonApi('PATCH', $path, $this->leads['a'], $this->patchDocument($webhook->uuid(), ['enabled' => NULL]));
    self::assertSame(200, $status, (string) json_encode($document));
    self::assertFalse((bool) $this->reload($webhook->uuid())->get('enabled')->value);
  }

  /**
   * The secret is written, generated or limited, and never returned.
   */
  public function testSecretIsWriteOnly(): void {
    $token = $this->uid1Token('a');
    $secret = str_repeat('k', 64);

    [$status, $document] = $this->jsonApi('POST', self::PATH, $token, $this->createDocument('a', 'with-secret', $secret));
    self::assertSame(201, $status, (string) json_encode($document['errors'] ?? []));
    self::assertArrayNotHasKey('secret', $document['data']['attributes']);
    $uuid = $document['data']['id'];
    self::assertSame($secret, $this->reload($uuid)->getSecret());

    [, $document] = $this->jsonApi('GET', self::PATH . '/' . $uuid, $token);
    self::assertArrayNotHasKey('secret', $document['data']['attributes']);
    [, $document] = $this->jsonApi('GET', self::PATH, $token);
    self::assertArrayNotHasKey('secret', $document['data'][0]['attributes']);
    [$status, $document] = $this->jsonApi('PATCH', self::PATH . '/' . $uuid, $token, $this->patchDocument($uuid, ['name' => 'still-hidden']));
    self::assertSame(200, $status);
    self::assertArrayNotHasKey('secret', $document['data']['attributes']);

    [$status] = $this->jsonApi('POST', self::PATH, $token, $this->createDocument('a', 'too-long', str_repeat('k', 65)));
    self::assertSame(422, $status);

    [$status, $document] = $this->jsonApi('POST', self::PATH, $token, $this->createDocument('a', 'generated'));
    self::assertSame(201, $status);
    self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->reload($document['data']['id'])->getSecret());
  }

  /**
   * JSON:API grants what the web UI grants, to the same people.
   */
  public function testPersonaMatrix(): void {
    $workspace = $this->fixture('a', 'bb_workspace');
    $contributor = $this->member('a');
    $this->addMembership($workspace, $contributor, ['contributor']);
    $guest = $this->createAccount('north-guest');
    $this->addMembership($workspace, $guest, ['guest']);
    $webhook = $this->newWebhook('a', ['group_id' => $this->fixture('a', 'bb_group')->id()]);
    $webhook->save();
    $path = self::PATH . '/' . $webhook->uuid();

    [$status, $document] = $this->jsonApi('POST', self::PATH, $this->leads['a'], $this->createDocument('a', 'lead-hook'));
    self::assertSame(201, $status, (string) json_encode($document['errors'] ?? []));
    [$status] = $this->jsonApi('PATCH', $path, $this->leads['a'], $this->patchDocument($webhook->uuid(), ['name' => 'lead-renamed']));
    self::assertSame(200, $status);
    [, $document] = $this->jsonApi('GET', self::PATH, $this->leads['a']);
    self::assertContains($webhook->uuid(), array_column($document['data'], 'id'));

    $before = count($this->queryIdsAs('bb_webhook', $this->leads['a']));
    // Who holds `create bb_webhook` elsewhere passes create access, which has
    // no row to fence; validation (tenancy, references) then refuses it: 422.
    $denied = [
      'south-lead' => [$this->leads['b'], 422],
      'north-contributor' => [$contributor, 403],
      'north-guest' => [$guest, 403],
      'no-bakery' => [$this->createAccount('no-bakery'), 403],
      'anonymous' => [new AnonymousUserSession(), 403],
      'south-lead client_credentials token' => [$this->sessionToken($this->leads['b']), 422],
    ];
    foreach ($denied as $persona => [$account, $create_status]) {
      [$status] = $this->jsonApi('POST', self::PATH, $account, $this->createDocument('a', "$persona-hook"));
      self::assertSame($create_status, $status, "$persona may not create a Northside webhook");
      [$status] = $this->jsonApi('PATCH', $path, $account, $this->patchDocument($webhook->uuid(), ['name' => $persona]));
      self::assertSame(403, $status, "$persona may not update a Northside webhook");
      [, $document] = $this->jsonApi('GET', self::PATH, $account);
      self::assertNotContains($webhook->uuid(), array_column($document['data'] ?? [], 'id'), "$persona does not list it");
    }
    self::assertSame('lead-renamed', $this->reload($webhook->uuid())->label());
    self::assertCount($before, $this->queryIdsAs('bb_webhook', $this->leads['a']), 'no denied persona stored a webhook');
  }

}
