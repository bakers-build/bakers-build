<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Workspace;

use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\bb_core\Access\WorkspaceTransferAccess;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The Transfer workspace action: who sees it, what it offers and confirms.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class WorkspaceTransferFormTest extends KernelTestBase {

  use WorkspaceTransferFixtureTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'field', 'filter', 'og', 'island', 'bb_core',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installTransferFixture();
    $this->config('og.settings')->set('group_manager_full_access', FALSE)->save();
    $this->container->get('router.builder')->rebuild();
    $this->container->get('theme_installer')->install(['bb_theme']);
  }

  /**
   * Whether the transfer route admits the account.
   */
  private function mayTransfer(BbWorkspaceInterface $workspace, UserInterface $account): bool {
    return WorkspaceTransferAccess::access($workspace, $account)->isAllowed();
  }

  /**
   * The transfer form, built at the given step.
   *
   * @param \Drupal\bb_core\Entity\BbWorkspaceInterface $source
   *   The workspace to transfer.
   * @param array<string, mixed> $storage
   *   Form state storage, e.g. the chosen target.
   *
   * @return array<string, mixed>
   *   The built form.
   */
  private function build(BbWorkspaceInterface $source, array $storage = []): array {
    $form_object = $this->container->get('entity_type.manager')->getFormObject('bb_workspace', 'transfer');
    $form_object->setEntity($source);
    $form_state = (new FormState())->setStorage($storage);
    return $this->container->get('form_builder')->buildForm($form_object, $form_state);
  }

  /**
   * Submits the confirmation step.
   */
  private function confirm(BbWorkspaceInterface $source, BbWorkspaceInterface $target, string $slug): FormStateInterface {
    $form_object = $this->container->get('entity_type.manager')->getFormObject('bb_workspace', 'transfer');
    $form_object->setEntity($source);
    $form_state = (new FormState())->setStorage(['target' => (int) $target->id()])->setValue('confirm_slug', $slug);
    $this->container->get('form_builder')->submitForm($form_object, $form_state);
    return $form_state;
  }

  /**
   * The owner sees Transfer in the danger zone; nobody else reaches it.
   */
  public function testDangerZoneOffersTransferToOwnerOnly(): void {
    $source = $this->provision('Source');
    $this->provision('Target');
    $form = $this->container->get('entity.form_builder')->getForm($source, 'settings');
    $transfer = $form['danger_zone']['#slots']['actions']['transfer'] ?? NULL;
    self::assertIsArray($transfer);
    self::assertSame('bb_theme:danger_action', $transfer['#component']);
    self::assertSame('Transfer workspace', (string) $transfer['#props']['title']);
    $button = $transfer['#slots']['action'];
    self::assertSame('danger', $button['#props']['variant']);
    self::assertSame(Url::fromRoute('entity.bb_workspace.transfer_form', ['bb_workspace' => $source->id()])->toString(), $button['#props']['href']);
    self::assertTrue($this->mayTransfer($source, $this->owner));

    $lead = $this->account('other-lead');
    $this->addMembership($source, $lead, ['lead']);
    $admin = $this->account('site-admin', ['administer bakers']);
    foreach ([$lead, $admin] as $account) {
      self::assertFalse($this->mayTransfer($source, $account), $account->getAccountName() . ' may not transfer');
    }
    $this->setCurrentUser($lead);
    $this->container->get('entity_type.manager')->getAccessControlHandler('bb_workspace')->resetCache();
    $form = $this->container->get('entity.form_builder')->getForm($source, 'settings');
    self::assertArrayNotHasKey('transfer', $form['danger_zone']['#slots']['actions'] ?? []);
  }

  /**
   * The target select lists the owner's other workspaces only.
   */
  public function testTargetsAreOtherOwnedWorkspaces(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $other = $this->account('other');
    $this->provision('Foreign', $other);

    $form = $this->build($source);
    self::assertSame([(int) $target->id() => 'Target'], array_map('strval', array_diff_key($form['target']['#options'], ['' => TRUE])));

    $single = $this->account('single');
    $lonely = $this->provision('Lonely', $single);
    $this->setCurrentUser($single);
    $form = $this->build($lonely);
    self::assertArrayNotHasKey('target', $form);
    self::assertStringContainsString('You own no other workspace.', (string) $form['none']['#markup']);
  }

  /**
   * The confirmation names counts and consequences; a refusal hides submit.
   */
  public function testConfirmationShowsCountsWarningsAndRefusals(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $group = $this->make('bb_group', ['name' => 'Clients', 'workspace_id' => $source->id()]);
    $this->make('bb_project', ['name' => 'Shop', 'group_id' => $group->id()]);

    $form = $this->build($source, ['target' => (int) $target->id()]);
    $text = $this->text($form['summary'] ?? []);
    self::assertStringContainsString('Projects: 1', $text);
    self::assertStringContainsString('Groups: 1', $text);
    $warnings = $this->text($form['warnings'] ?? []);
    self::assertStringContainsString('/source/', $warnings);
    self::assertStringContainsString('conductor', $warnings);
    self::assertArrayHasKey('confirm_slug', $form);
    self::assertNotFalse($form['actions']['submit']['#access'] ?? TRUE);

    $targetGroup = $this->make('bb_group', ['name' => 'Internal', 'workspace_id' => $target->id()]);
    $this->make('bb_project', ['name' => 'Shop', 'group_id' => $targetGroup->id()]);
    $form = $this->build($source, ['target' => (int) $target->id()]);
    self::assertStringContainsString('Shop', $this->text($form['refusals'] ?? []));
    self::assertFalse($form['actions']['submit']['#access']);
    self::assertArrayNotHasKey('confirm_slug', $form);
  }

  /**
   * The typed slug confirms; the transfer runs and lands on the settings.
   */
  public function testSlugConfirmsTheTransfer(): void {
    $source = $this->provision('Source');
    $target = $this->provision('Target');
    $group = $this->make('bb_group', ['name' => 'Clients', 'workspace_id' => $source->id()]);

    $form_state = $this->confirm($source, $target, 'wrong');
    self::assertArrayHasKey('confirm_slug', $form_state->getErrors());
    self::assertSame((int) $source->id(), $this->workspaceOf($group));

    $form_state = $this->confirm($source, $target, $source->getSlug());
    self::assertSame([], $form_state->getErrors());
    self::assertSame((int) $target->id(), $this->workspaceOf($group));
    $redirect = $form_state->setProgrammed(FALSE)->getRedirect();
    self::assertInstanceOf(Url::class, $redirect);
    self::assertSame('bb_core.bb_workspace.settings', $redirect->getRouteName());
    $messages = array_map(fn($m) => strip_tags((string) $m), $this->container->get('messenger')->messagesByType('status'));
    self::assertSame(['Moved everything into Target. Source can now be deleted.'], $messages);
  }

  /**
   * The plain text of a render array.
   *
   * @param array<string, mixed> $build
   *   The render array.
   */
  private function text(array $build): string {
    return trim(preg_replace('/\s+/', ' ', strip_tags((string) $this->container->get('renderer')->renderInIsolation($build))) ?? '');
  }

}
