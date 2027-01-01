<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_webhook\Kernel;

use Drupal\bb_core\Access\BbWorkspaceCreateAccess;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_webhook\Entity\BbWebhookInterface;
use Drupal\Core\Config\FileStorage;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Tests\bb_core\Kernel\PublishedKeyUpdateTrait;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Only a workspace Admin manages that workspace's webhooks.
 */
#[Group('bb_webhook')]
#[RunTestsInSeparateProcesses]
final class WebhookAccessTest extends WebhookKernelTestBase {

  use PublishedKeyUpdateTrait;

  /**
   * One saved webhook per scope of side a, keyed by scope.
   *
   * @return array<string, \Drupal\bb_webhook\Entity\BbWebhookInterface>
   *   The webhooks.
   */
  private function webhooksOfA(): array {
    $webhooks = [
      'workspace' => $this->newWebhook('a'),
      'project' => $this->newWebhook('a', ['project_id' => $this->fixture('a', 'bb_project')->id()]),
      'group' => $this->newWebhook('a', ['group_id' => $this->fixture('a', 'bb_group')->id()]),
    ];
    foreach ($webhooks as $webhook) {
      $webhook->save();
    }
    return $webhooks;
  }

  /**
   * The lead manages webhooks of every scope of the own workspace.
   */
  public function testLeadManagesAllScopes(): void {
    foreach ($this->webhooksOfA() as $scope => $webhook) {
      foreach (['view', 'update', 'delete'] as $operation) {
        $this->assertTrue($webhook->access($operation, $this->leads['a']), "lead may $operation a $scope webhook");
      }
    }
    $handler = $this->container->get('entity_type.manager')->getAccessControlHandler('bb_webhook');
    $this->assertTrue($handler->createAccess(NULL, $this->leads['a']));
  }

  /**
   * A disabled webhook stays visible to the lead, who enables it again.
   */
  public function testDisabledWebhookStaysVisibleAndCanBeEnabled(): void {
    $contributor = $this->member('a');
    $this->addMembership($this->fixture('a', 'bb_workspace'), $contributor, ['contributor']);
    $webhook = $this->newWebhook('a', ['enabled' => FALSE]);
    $webhook->save();
    $this->assertTrue($webhook->access('view', $this->leads['a']));
    $this->assertSame([(int) $webhook->id()], $this->queryIdsAs('bb_webhook', $this->leads['a']));
    foreach ([$this->leads['b'], $contributor] as $denied) {
      $this->assertFalse($webhook->access('view', $denied));
      $this->assertSame([], $this->queryIdsAs('bb_webhook', $denied));
    }

    $this->assertTrue($webhook->access('update', $this->leads['a']));
    $webhook->set('enabled', TRUE);
    $this->assertSame([], $this->violations($webhook));
    $webhook->save();
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_webhook')->loadUnchanged($webhook->id());
    $this->assertInstanceOf(BbWebhookInterface::class, $stored);
    $this->assertTrue((bool) $stored->get('enabled')->value);
  }

  /**
   * The update makes the switch the published key and keeps every state.
   */
  public function testPublishedKeyUpdate(): void {
    $ids = array_map(static fn (BbWebhookInterface $webhook): int => (int) $webhook->id(), array_values($this->webhooksOfA()));
    $this->container->get('module_handler')->loadInclude('bb_webhook', 'install');
    $this->assertPublishedKeyUpdate('bb_webhook', 'enabled', $ids, static fn () => bb_webhook_update_11001());
  }

  /**
   * A contributor of the same workspace is denied everything.
   */
  public function testContributorDenied(): void {
    $contributor = $this->member('a');
    $this->addMembership($this->fixture('a', 'bb_workspace'), $contributor, ['contributor']);
    $this->addMembership($this->fixture('a', 'bb_team'), $contributor, []);
    foreach ($this->webhooksOfA() as $scope => $webhook) {
      foreach (['view', 'update', 'delete'] as $operation) {
        $this->assertFalse($webhook->access($operation, $contributor), "contributor may not $operation a $scope webhook");
      }
    }
    $handler = $this->container->get('entity_type.manager')->getAccessControlHandler('bb_webhook');
    $this->assertFalse($handler->createAccess(NULL, $contributor));
    foreach (['view', 'update', 'delete'] as $operation) {
      $this->assertFalse($this->webhooksOfA()['workspace']->access($operation, new AnonymousUserSession()));
    }
  }

  /**
   * The add routes' create check passes only the workspace's own Admin.
   */
  public function testAddRouteCreateAccess(): void {
    $check = $this->container->get('bb_core.workspace_create_access');
    self::assertInstanceOf(BbWorkspaceCreateAccess::class, $check);
    $workspace = $this->fixture('a', 'bb_workspace');
    $contributor = $this->member('a');
    $this->addMembership($workspace, $contributor, ['contributor']);
    $this->assertTrue($check->check('bb_webhook', $workspace, $this->leads['a'])->isAllowed());
    $this->assertFalse($check->check('bb_webhook', $workspace, $this->leads['b'])->isAllowed());
    $this->assertFalse($check->check('bb_webhook', $workspace, $contributor)->isAllowed());
  }

  /**
   * Another workspace's Admin is denied everything.
   */
  public function testForeignLeadDenied(): void {
    foreach ($this->webhooksOfA() as $scope => $webhook) {
      foreach (['view', 'update', 'delete'] as $operation) {
        $this->assertFalse($webhook->access($operation, $this->leads['b']), "foreign lead may not $operation a $scope webhook");
      }
    }
  }

  /**
   * An Admin of b who is only a Contributor of a cannot place a webhook in a.
   *
   * Create has no entity to fence, so this is the only bound on a write that
   * does not pass the add routes.
   */
  public function testForeignWorkspaceCreateRejected(): void {
    $this->addMembership($this->fixture('a', 'bb_workspace'), $this->leads['b'], ['contributor']);
    $webhook = $this->newWebhook('a', ['owner_user_id' => $this->leads['b']->id()]);
    $this->assertContains('You may not place this in that tenancy.', $this->violations($webhook, $this->leads['b']));
    $this->assertSame([], $this->violations($this->newWebhook('a'), $this->leads['a']));
  }

  /**
   * A team lead without the workspace Admin rank is denied like a Contributor.
   */
  public function testTeamLeadDenied(): void {
    $team_lead = $this->member('a');
    $this->addMembership($this->fixture('a', 'bb_workspace'), $team_lead, ['contributor']);
    $membership = $this->addMembership($this->fixture('a', 'bb_team'), $team_lead, ['lead']);
    $this->assertTrue($membership->hasRole('bb_team-bb_team-lead'), 'the team lead role is installed');
    foreach ($this->webhooksOfA() as $scope => $webhook) {
      foreach (['view', 'update', 'delete'] as $operation) {
        $this->assertFalse($webhook->access($operation, $team_lead), "team lead may not $operation a $scope webhook");
      }
    }
    $handler = $this->container->get('entity_type.manager')->getAccessControlHandler('bb_webhook');
    $this->assertFalse($handler->createAccess(NULL, $team_lead));
  }

  /**
   * The add routes, whose response shows the secret once, are never stored.
   */
  public function testAddResponsesAreNotStored(): void {
    foreach (['project', 'group', 'workspace'] as $scope) {
      $request = Request::create('/');
      $request->attributes->set('_route', "entity.bb_webhook.add_for_$scope");
      $event = new ResponseEvent($this->container->get('http_kernel'), $request, HttpKernelInterface::MAIN_REQUEST, new Response());
      $this->container->get('event_dispatcher')->dispatch($event, KernelEvents::RESPONSE);
      $this->assertStringContainsString('no-store', (string) $event->getResponse()->headers->get('Cache-Control'), "$scope add");
    }
  }

  /**
   * Nobody reads the secret through field access; the lead may write it.
   */
  public function testSecretIsWriteOnly(): void {
    $webhook = $this->webhooksOfA()['workspace'];
    $this->assertFalse($webhook->get('secret')->access('view', $this->leads['a']), 'secret view is denied');
    $this->assertTrue($webhook->get('secret')->access('edit', $this->leads['a']), 'secret edit follows update access');
    $this->assertTrue($webhook->get('url')->access('view', $this->leads['a']));
  }

  /**
   * Queries and each tab list only the own scope's webhooks.
   */
  public function testViewListsOnlyOwnScope(): void {
    $own = $this->webhooksOfA();
    $foreign = $this->newWebhook('b');
    $foreign->save();
    $ids = array_map(static fn (BbWebhookInterface $webhook): int => (int) $webhook->id(), $own);
    sort($ids);
    $this->assertSame($ids, $this->queryIdsAs('bb_webhook', $this->leads['a']));
    $this->assertSame([], $this->queryIdsAs('bb_webhook', new AnonymousUserSession()));

    $source = new FileStorage(DRUPAL_ROOT . '/../config/sync');
    $data = $source->read('views.view.bb_webhooks');
    self::assertIsArray($data);
    // The canvas extender's module is not under test; the query is.
    foreach (array_keys($data['display']) as $display) {
      unset($data['display'][$display]['display_options']['display_extenders']);
    }
    $this->container->get('entity_type.manager')->getStorage('view')->create($data)->save();
    $workspace = $this->fixture('a', 'bb_workspace');
    self::assertInstanceOf(BbWorkspaceInterface::class, $workspace);
    $slug = $workspace->getSlug();
    $tabs = [
      'project_list' => [$slug, $this->fixture('a', 'bb_project')->id()],
      'group_list' => [$slug, $this->fixture('a', 'bb_group')->id()],
      'workspace_list' => [$slug],
    ];
    $this->container->get('current_user')->setAccount($this->leads['a']);
    foreach ($tabs as $display => $args) {
      $view = Views::getView('bb_webhooks');
      self::assertNotNull($view);
      $view->setDisplay($display);
      $view->preExecute($args);
      $view->execute();
      $listed = array_map(static fn ($row): int => (int) $row->_entity->id(), $view->result);
      $scope = str_replace('_list', '', $display);
      $this->assertSame([(int) $own[$scope]->id()], $listed, "$display lists only its own scope");
      // No detail page: the name opens the edit form, in the shell dialog.
      $name = (string) $view->style_plugin->getField(0, 'edit_dialog_bb_webhook');
      $edit = $own[$scope]->toUrl('edit-form')->toString();
      $this->assertStringContainsString('href="' . $edit . '?destination=', $name, "$display links the name to the edit form");
      $this->assertMatchesRegularExpression('#hx-get="' . preg_quote($edit, '#') . '\?[^"]*_wrapper_format=island_dialog#', $name, "$display opens the edit form in the dialog");
      $this->assertStringContainsString('>' . $own[$scope]->label() . '</a>', $name, "$display shows the name");
    }
  }

}
