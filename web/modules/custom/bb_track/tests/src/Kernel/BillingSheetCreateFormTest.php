<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Tests\bb_core\Kernel\Statistics\InsightsFixtureTrait;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Form\BillingSheetCreateForm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Creating a billing sheet from a row of the Budgets tab.
 */
#[CoversClass(BillingSheetCreateForm::class)]
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class BillingSheetCreateFormTest extends WorkTimeTestBase {

  use BillingSheetFixtureTrait;
  use FeeFixtureTrait;
  use InsightsFixtureTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['bb_conductor', 'bb_comment', 'bb_thread', 'bb_run', 'bb_term'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installFees();
    $this->installConfig(['system', 'user']);
    $this->container->get('router.builder')->rebuild();
    $this->installInsightsFigures();
  }

  /**
   * The open time prefills the period; the confirmed draft opens.
   */
  public function testCreatesDraftOfOpenTime(): void {
    $this->terms(['billing_type' => 'time_material', 'hourly_rate' => '100']);
    $entries = [$this->worklog('2026-08-03'), $this->worklog('2026-08-20')];
    $form = $this->form();
    self::assertSame(['2026-08-03', '2026-08-20'], [$form['from']['#default_value'], $form['to']['#default_value']]);
    self::assertArrayNotHasKey('fees', $form);

    $state = $this->submit(['from' => '2026-08-03', 'to' => '2026-08-10']);
    self::assertSame([], $state->getErrors());
    $sheet = $this->onlySheet();
    self::assertSame(['draft', [(int) $entries[0]->id()]], [$sheet->get('state')->value, $this->members($sheet)]);
    // Core hides the redirect of a programmed submit.
    self::assertSame($sheet->toUrl('canonical')->toString(), $state->setProgrammed(FALSE)->getRedirect()->toString());
  }

  /**
   * A refused period shows its reason and saves nothing.
   */
  public function testRefusedPeriodSavesNothing(): void {
    $this->terms(['billing_type' => 'time_material', 'hourly_rate' => '100']);
    $this->worklog('2026-08-03');
    foreach ([['2026-08-10', '2026-08-01'], ['2026-07-01', '2026-07-31']] as [$from, $to]) {
      $state = $this->submit(['from' => $from, 'to' => $to]);
      self::assertCount(1, $this->container->get('messenger')->deleteByType('error'), "$from to $to says why.");
      self::assertTrue($state->isRebuilding());
    }
    self::assertNotSame([], $this->submit(['from' => '', 'to' => ''])->getErrors());
    self::assertSame([], $this->storage()->loadMultiple());
  }

  /**
   * Due fees come ticked; a sheet without any of them is refused.
   */
  public function testFixedFeeNeedsOneFee(): void {
    $this->releasedFee();
    $form = $this->form();
    self::assertSame(['single'], $form['fees']['#default_value']);
    self::assertSame(['single'], array_keys($form['fees']['#options']));

    $this->submit(['from' => '2026-08-01', 'to' => '2026-08-31', 'fees' => []]);
    self::assertSame(['Choose at least one fee: only a sheet with a fee can be billed.'], $this->refusals());
    self::assertSame([], $this->storage()->loadMultiple());

    $this->submit(['from' => '2026-08-01', 'to' => '2026-08-31', 'fees' => ['single' => 'single']]);
    self::assertSame(['single'], array_column($this->onlySheet()->get('fees')->getValue(), 'value'));
  }

  /**
   * A fee taken while the dialog was open is refused with its reason.
   */
  public function testFeeTakenMeanwhileIsRefused(): void {
    $this->releasedFee();
    $taken = $this->sheetWithFees('draft', 'single');
    $this->submit(['from' => '2026-08-01', 'to' => '2026-08-31', 'fees' => ['single' => 'single']]);
    $refusals = $this->refusals();
    self::assertCount(1, $refusals);
    self::assertStringNotContainsString('not allowed', $refusals[0]);
    self::assertSame([(int) $taken->id()], array_map('intval', array_keys($this->storage()->loadMultiple())));
  }

  /**
   * With nothing to bill the page says so and offers no button.
   */
  public function testNothingToBill(): void {
    $this->terms(['billing_type' => 'non_billable']);
    $form = $this->form();
    self::assertFalse($form['actions']['submit']['#access']);
    self::assertArrayNotHasKey('from', $form);
  }

  /**
   * Another workspace, a hidden project and unreadable prices answer 404.
   */
  public function testUnseenAccountsAre404(): void {
    $this->worklog('2026-08-03');
    $south = $this->container->get('entity_type.manager')->getStorage('bb_workspace')
      ->create(['name' => 'South', 'slug' => 'south']);
    $south->save();
    assert($south instanceof BbWorkspaceInterface);
    $this->assertNotFound($south);
    $this->container->get('current_user')->setAccount($this->peer);
    $this->assertNotFound($this->fixtureWorkspace());
    $this->container->get('current_user')->setAccount($this->employee);
    $this->project->set('owner_user_id', $this->createUser([], 'stranger')->id())->set('teams', [])->save();
    $this->assertNotFound($this->fixtureWorkspace());
  }

  /**
   * Asserts the form does not exist in this workspace.
   */
  private function assertNotFound(BbWorkspaceInterface $workspace): void {
    try {
      $this->form($workspace);
      self::fail('The form is shown.');
    }
    catch (NotFoundHttpException) {
      $this->addToAssertionCount(1);
    }
  }

  /**
   * The built form of the fixture account.
   *
   * @return array<string, mixed>
   *   The form.
   */
  private function form(?BbWorkspaceInterface $workspace = NULL): array {
    return $this->container->get('form_builder')->getForm(BillingSheetCreateForm::class, $workspace ?? $this->fixtureWorkspace(), $this->account());
  }

  /**
   * Submits the form with these values.
   *
   * @param array<string, mixed> $values
   *   The values.
   */
  private function submit(array $values): FormStateInterface {
    $state = new FormState();
    $state->setValues($values);
    $this->container->get('form_builder')->submitForm(BillingSheetCreateForm::class, $state, $this->fixtureWorkspace(), $this->account());
    return $state;
  }

  /**
   * The error messages so far, which are then cleared.
   *
   * @return list<string>
   *   The messages.
   */
  private function refusals(): array {
    return array_values(array_map('strval', $this->container->get('messenger')->deleteByType('error')));
  }

  /**
   * Gives the fixture account a released single fee.
   */
  private function releasedFee(): void {
    $this->terms(['billing_type' => 'fixed_fee', 'fee_kind' => 'single', 'fixed_fee' => '900']);
    $this->container->get('bb_track.account_fees')->release($this->account(), 'single');
  }

  /**
   * Stores these terms on the fixture account.
   *
   * @param array<string, mixed> $terms
   *   The terms.
   */
  private function terms(array $terms): void {
    $this->container->get('bb_track.assignments')->saveAccount((int) $this->project->id(), ['name' => 'Project work'] + $terms, $this->accountId);
  }

  /**
   * The one stored sheet.
   */
  private function onlySheet(): BillingSheet {
    $sheets = $this->storage()->loadMultiple();
    self::assertCount(1, $sheets);
    $sheet = reset($sheets);
    assert($sheet instanceof BillingSheet);
    return $sheet;
  }

  /**
   * The billing sheet storage.
   */
  private function storage(): mixed {
    return $this->container->get('entity_type.manager')->getStorage('bb_track_billing_sheet');
  }

}
