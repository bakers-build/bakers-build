<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_ticket_trigger\Kernel;

use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_core\Kernel\ListRowLinkTestTrait;
use Drupal\Tests\bb_core\Kernel\ProjectsViewTestTrait;
use Drupal\bb_ticket_trigger\Entity\BbTicketTriggerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A trigger row acts in place: Edit, Pause/Resume, Delete; it opens no page.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TicketTriggerListTest extends KernelTestBase {

  use TicketTriggerTestTrait;
  use ProjectsViewTestTrait;
  use ListRowLinkTestTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image', 'system', 'user', 'serialization', 'options', 'entity',
    'state_machine', 'link', 'text', 'filter', 'markdown_easy', 'field', 'og',
    'plugin', 'consumers', 'simple_oauth', 'views', 'better_exposed_filters',
    'ui_patterns', 'ui_patterns_views', 'block', 'ui_patterns_field', 'display_builder', 'display_builder_entity_view', 'display_builder_views', 'island',
    'bb_core', 'bb_api_key', 'bb_ticket_trigger',
  ];

  /**
   * A paused trigger on workspace a's template.
   */
  private BbTicketTriggerInterface $trigger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installTriggerWorld();
    $this->freezeTriggerTime('2026-10-20T00:00:00Z');
    $this->fixture('a', 'bb_workspace')->set('slug', 'space-a')->save();
    $this->installConfig(['views']);
    $this->installShippedView('views.view.bb_ticket_triggers');
    $this->trigger = $this->newTrigger('a');
    $this->trigger->save();
    $this->container->get('current_user')->setAccount($this->lead('a'));
  }

  /**
   * A row's menu edits, toggles and deletes; the summary opens no page.
   */
  public function testRowOffersItsActionsAndOpensNoTriggerPage(): void {
    $template = $this->triggerTemplate('a');
    $base = '/space-a/ticket-template/' . $template->id() . '/trigger/' . $this->trigger->id();
    self::assertFalse($this->container->get('entity_type.manager')->getDefinition('bb_ticket_trigger')->hasLinkTemplate('canonical'), 'a trigger has no page');

    $html = $this->renderListDisplay('bb_ticket_triggers', 'template_list', ['space-a', (string) $template->id()]);

    self::assertStringNotContainsString('href="' . $base . '"', $html, 'no link opens the trigger itself');
    self::assertStringContainsString('href="' . $base . '/edit', $html, 'Edit');
    self::assertStringContainsString('data-action-menu', $html, 'The row carries its action menu.');
    self::assertStringContainsString('href="' . $base . '/delete', $html, 'Delete');
    self::assertMatchesRegularExpression('#data-hx-get="[^"]*_wrapper_format=island_dialog[^"]*"[^>]*role="menuitem"[^>]*>\s*(Pause|Resume)#', $html, 'Pause or Resume opens its confirmation in the overlay');
  }

  /**
   * A guest gets no action; the routes stay denied.
   */
  public function testGuestGetsNoAction(): void {
    $guest = $this->createAccount('north-guest');
    $this->addMembership($this->fixture('a', 'bb_workspace'), $guest, ['guest']);
    $this->container->get('current_user')->setAccount($guest);

    $parameters = $this->trigger->toUrl('edit-form')->getRouteParameters();
    self::assertFalse($this->trigger->toUrl('edit-form')->access($guest));
    self::assertFalse(Url::fromRoute('entity.bb_ticket_trigger.toggle_form', $parameters)->access($guest));
    self::assertFalse($this->trigger->toUrl('delete-form')->access($guest));
  }

}
