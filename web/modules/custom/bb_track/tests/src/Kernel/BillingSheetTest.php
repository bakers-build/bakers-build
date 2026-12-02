<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers the billing sheet entity, its worklog link and its access.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class BillingSheetTest extends WorkTimeTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_track_billing_sheet');
  }

  /**
   * A sheet saves with its fields and the worklog field points at it.
   */
  public function testSheetSavesAndWorklogReferencesIt(): void {
    $sheet = $this->sheet();
    self::assertSame('draft', $sheet->get('state')->value);
    self::assertSame('BS-2026-0001', $sheet->get('number')->value);
    $fields = $this->container->get('entity_field.manager')->getBaseFieldDefinitions('bb_track_worklog');
    self::assertArrayHasKey('billing_sheet_id', $fields);
    self::assertSame('bb_track_billing_sheet', $fields['billing_sheet_id']->getSetting('target_type'));
    self::assertFalse((new \ReflectionProperty('Drupal\bb_track\Entity\Worklog', 'billingTransition'))->getDefaultValue());
  }

  /**
   * A sheet is never deleted, by anyone.
   */
  public function testDeleteIsRefused(): void {
    $sheet = $this->sheet();
    self::assertTrue($sheet->access('delete', $this->employee, TRUE)->isForbidden());
    $this->expectException(EntityStorageException::class);
    $this->expectExceptionMessage('retained');
    $sheet->delete();
  }

  /**
   * A sheet keeps its account, so its project cannot be deleted either.
   */
  public function testSheetBlocksDeletingItsProject(): void {
    $sheet = $this->sheet();
    $blockers = $this->container->get('bb_core.entity_delete_rules')->references($this->project)['block'];
    self::assertSame(['bb_track_billing_sheet:' . $sheet->id()], array_map(fn($e) => $e->getEntityTypeId() . ':' . $e->id(), $blockers));
    try {
      $this->project->delete();
      self::fail('The project was deleted.');
    }
    catch (EntityStorageException) {
    }
    $types = $this->container->get('entity_type.manager');
    self::assertNotNull($types->getStorage('bb_project')->loadUnchanged($this->project->id()));
    self::assertNotNull($types->getStorage('bb_track_account')->loadUnchanged($this->accountId));
    // The delete form names the blocker by its number and counts sheets.
    self::assertSame($sheet->get('number')->value, $sheet->label());
    self::assertSame('2 billing sheets', (string) $sheet->getEntityType()->getCountLabel(2));
  }

  /**
   * Only a lead of the sheet's workspace views it; nobody updates it.
   */
  public function testAccessFollowsTheWorkspaceLead(): void {
    $sheet = $this->sheet();
    self::assertTrue($sheet->access('view', $this->employee));
    self::assertTrue($sheet->access('update', $this->employee, TRUE)->isForbidden(), 'Only the service writes a sheet.');
    self::assertFalse($sheet->access('view', $this->peer), 'A contributor is refused.');
    self::assertFalse($sheet->access('update', $this->peer));
    $member = $this->createUser([], 'plain-member');
    assert($member instanceof UserInterface);
    $this->addMembership($this->fixtureWorkspace(), $member, ['member']);
    self::assertFalse($sheet->access('view', $member), 'A member is refused.');

    $south = $this->container->get('entity_type.manager')->getStorage('bb_workspace')
      ->create(['name' => 'South', 'slug' => 'south']);
    $south->save();
    $lead = $this->createUser([], 'south-lead');
    assert($lead instanceof UserInterface);
    $this->addMembership($south, $lead, ['lead']);
    self::assertFalse($sheet->access('view', $lead), 'A lead elsewhere is refused.');
    self::assertFalse($sheet->access('update', $lead));
  }

  /**
   * Access-checked entity queries return only managed workspaces' sheets.
   */
  public function testQueryAccessNarrowsToManagedWorkspaces(): void {
    $sheet = $this->sheet();
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_track_billing_sheet');
    $ids = static fn(): array => array_values($storage->getQuery()->accessCheck(TRUE)->execute());
    $this->container->get('current_user')->setAccount($this->employee);
    self::assertSame([(int) $sheet->id()], array_map('intval', $ids()));
    $this->container->get('current_user')->setAccount($this->peer);
    self::assertSame([], $ids());
  }

  /**
   * JSON:API exposes no billing sheet resource; the service is the writer.
   */
  public function testJsonApiResourceTypeIsDisabled(): void {
    $repository = $this->container->get('jsonapi.resource_type.repository');
    self::assertTrue($repository->get('bb_track_billing_sheet', 'bb_track_billing_sheet')->isInternal());
    self::assertFalse($repository->get('bb_track_worklog', 'bb_track_worklog')->isFieldEnabled('billing_sheet_id'));
  }

  /**
   * The update hook is a no-op when the entity and field are installed.
   */
  public function testUpdateHookIsSafeOnInstalledSite(): void {
    $this->container->get('module_handler')->loadInclude('bb_track', 'install');
    bb_track_update_11001();
    self::assertNotNull($this->container->get('entity.definition_update_manager')->getEntityType('bb_track_billing_sheet'));
  }

  /**
   * A draft sheet of the fixture workspace.
   */
  private function sheet(): BillingSheet {
    $sheet = $this->container->get('entity_type.manager')->getStorage('bb_track_billing_sheet')->create([
      'workspace_id' => $this->fixtureWorkspace()->id(),
      'account_id' => $this->accountId,
      'number' => 'BS-2026-0001',
      'sequence' => 1,
      'period_from' => '2026-08-01',
      'period_to' => '2026-08-31',
      'owner_user_id' => $this->employee->id(),
    ]);
    assert($sheet instanceof BillingSheet);
    $sheet->save();
    return $sheet;
  }

}
