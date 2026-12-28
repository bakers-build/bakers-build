<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\bb_track\AccountFees;
use Drupal\bb_track\LockContention;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Fees are saved, released and taken back in one place, by account editors.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class AccountFeesTest extends WorkTimeTestBase {

  use BillingSheetFixtureTrait;
  use FeeFixtureTrait;

  private const int NOW = 1798761600;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // A real lock, so a second holder can keep the account lock busy.
    $container->register('lock', DatabaseLockBackend::class)->addArgument(new Reference('database'));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installFees();
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(self::NOW);
    $time->method('getCurrentTime')->willReturn(self::NOW);
    $this->container->set('datetime.time', $time);
    // Built with the real clock when setUp saved the account.
    $this->container->set('bb_track.account_fees', NULL);
  }

  /**
   * A release stores who and when; a planned date alone releases nothing.
   */
  public function testSingleFeeIsReleasedAndTakenBack(): void {
    $this->fees()->saveFees($this->account(), [
      'billing_type' => 'fixed_fee',
      'fixed_fee' => '100',
      'fee_planned' => '2020-01-01',
    ], NULL);
    self::assertFalse($this->fees()->fees($this->account())['single']['due']);

    $this->fees()->release($this->account(), 'single');
    $account = $this->account();
    self::assertSame([(string) self::NOW, (string) $this->employee->id()], [
      $account->get('fee_released')->value,
      $account->get('fee_released_by')->target_id,
    ]);
    self::assertTrue($this->fees()->fees($account)['single']['due']);
    $this->assertRefused('already released', fn() => $this->fees()->release($this->account(), 'single'));
    $this->assertRefused('is released', fn() => $this->fees()->saveFees($this->account(), ['fixed_fee' => '200'], NULL));
    $this->assertRefused('is released', fn() => $this->account()->set('fixed_fee', '200')->save());

    $this->fees()->takeBack($this->account(), 'single');
    self::assertTrue($this->account()->get('fee_released')->isEmpty() && $this->account()->get('fee_released_by')->isEmpty());
    $this->assertRefused('not released', fn() => $this->fees()->takeBack($this->account(), 'single'));
    $this->fees()->saveFees($this->account(), ['fixed_fee' => '200'], NULL);
    self::assertSame(20000, $this->fees()->fees($this->account())['single']['amount']);
  }

  /**
   * Terms given as they are stored change nothing: an empty kind stays empty.
   */
  public function testUnchangedTermsAreNotWritten(): void {
    $this->account()->set('billing_type', 'fixed_fee')->set('fee_kind', NULL)->set('fixed_fee', '500')->save();
    $this->fees()->saveFees($this->account(), [
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'single',
      'fixed_fee' => '500',
    ], NULL);
    self::assertNull($this->account()->get('fee_kind')->value);
    $this->fees()->saveFees($this->account(), ['fixed_fee' => '600'], NULL);
    self::assertSame([NULL, 600.0], [
      $this->account()->get('fee_kind')->value,
      (float) $this->account()->get('fixed_fee')->value,
    ]);
  }

  /**
   * Milestone fees keep their order, release one by one and lock then.
   */
  public function testMilestoneFees(): void {
    [$design, $build, $launch] = [
      $this->milestone('Design', '2027-02-01'),
      $this->milestone('Build'),
      $this->milestone('Launch'),
    ];
    $kind = ['billing_type' => 'fixed_fee', 'fee_kind' => 'milestones'];
    $this->fees()->saveFees($this->account(), $kind, [
      ['milestone' => $build, 'fee' => '200'],
      ['milestone' => $design, 'fee' => '100.50'],
    ]);
    $key = 'milestone:' . $design->uuid();
    $rows = $this->fees()->fees($this->account());
    self::assertSame(['milestone:' . $build->uuid(), $key], array_keys($rows));
    self::assertSame(['Design', 10050, '2027-02-01', FALSE], [
      $rows[$key]['label'],
      $rows[$key]['amount'],
      $rows[$key]['planned'],
      $rows[$key]['due'],
    ]);

    $this->fees()->release($this->account(), $key);
    self::assertSame([self::NOW, (int) $this->employee->id()], [
      $this->fees()->fees($this->account())[$key]['released'],
      $this->fees()->fees($this->account())[$key]['released_by']['uid'],
    ]);
    $this->assertRefused('released', fn() => $this->fees()->saveFees($this->account(), [], [
      ['milestone' => $design, 'fee' => '1'],
    ]));
    $this->assertRefused('released', fn() => $this->fees()->saveFees($this->account(), [], [
      ['milestone' => $build, 'fee' => '200'],
    ]));
    $this->assertRefused('released', fn() => $this->fees()->saveFees($this->account(), [
      'billing_type' => 'time_material',
    ], NULL));
    // Its place in the list is no term; other fees come and go.
    $this->fees()->saveFees($this->account(), [], [
      ['milestone' => $design, 'fee' => '100.50'],
      ['milestone' => $launch, 'fee' => '300'],
    ]);
    self::assertSame([$key, 'milestone:' . $launch->uuid()], array_keys($this->fees()->fees($this->account())));

    $this->fees()->takeBack($this->account(), $key);
    $this->fees()->saveFees($this->account(), ['billing_type' => 'time_material'], NULL);
    self::assertSame([NULL, []], [$this->account()->get('fee_kind')->value, $this->fees()->fees($this->account())]);
    self::assertSame([], $this->container->get('entity_type.manager')->getStorage('bb_track_milestone_fee')->loadMultiple());
  }

  /**
   * Wrong milestone fees save nothing.
   */
  public function testInvalidMilestoneFeesAreRefused(): void {
    $own = $this->milestone('Own');
    $foreign = $this->milestone('Foreign', NULL, (int) $this->secondProject()->id());
    $kind = ['billing_type' => 'fixed_fee', 'fee_kind' => 'milestones'];
    foreach ([
      'another project' => [['milestone' => $foreign, 'fee' => '1']],
      'twice' => [['milestone' => $own, 'fee' => '1'], ['milestone' => $own, 'fee' => '2']],
      'greater than zero' => [['milestone' => $own, 'fee' => '0']],
      'two decimals' => [['milestone' => $own, 'fee' => '1.005']],
    ] as $message => $fees) {
      $this->assertRefused($message, fn() => $this->fees()->saveFees($this->account(), $kind, $fees));
    }
    $this->assertRefused('Milestones account', fn() => $this->fees()->saveFees($this->account(), [], [
      ['milestone' => $own, 'fee' => '1'],
    ]));
    self::assertSame('time_material', $this->account()->get('billing_type')->value);
  }

  /**
   * Months end by themselves; changing the kind drops the old kind's terms.
   */
  public function testMonthsAreNotReleased(): void {
    $this->fees()->saveFees($this->account(), [
      'billing_type' => 'fixed_fee',
      'fixed_fee' => '100',
      'fee_planned' => '2027-01-01',
    ], NULL);
    $this->fees()->saveFees($this->account(), ['fee_kind' => 'monthly', 'month_first' => '2026-11'], NULL);
    self::assertNull($this->account()->get('fee_planned')->value);
    foreach (['release', 'takeBack'] as $method) {
      $this->assertRefused('month', fn() => $this->fees()->$method($this->account(), 'month:2026-11'));
    }
    $this->assertRefused('no fee', fn() => $this->fees()->release($this->account(), 'single'));
    $this->assertRefused('no fee', fn() => $this->fees()->release($this->account(), 'milestone:nope'));
  }

  /**
   * On a draft or billed sheet nothing is released, taken back or changed.
   */
  public function testTakenFeesStay(): void {
    $this->fees()->saveFees($this->account(), ['billing_type' => 'fixed_fee', 'fixed_fee' => '100'], NULL);
    $this->fees()->release($this->account(), 'single');
    foreach (['draft', 'billed'] as $state) {
      $sheet = $this->sheetWithFees($state, 'single');
      self::assertSame(['single' => (int) $sheet->id()], $this->fees()->takenKeys($this->account()));
      $this->assertRefused('billing sheet', fn() => $this->fees()->takeBack($this->account(), 'single'));
      $sheet->set('state', 'voided')->save();
    }
    self::assertSame([], $this->fees()->takenKeys($this->account()));
    $this->fees()->takeBack($this->account(), 'single');
    // Billed before releases existed: it cannot be released again.
    $this->sheetWithFees('billed', 'single');
    $this->assertRefused('billing sheet', fn() => $this->fees()->release($this->account(), 'single'));
  }

  /**
   * Only an account editor writes, and never on an archived account.
   */
  public function testWritersNeedProjectUpdateAccess(): void {
    $this->fees()->saveFees($this->account(), ['billing_type' => 'fixed_fee', 'fixed_fee' => '100'], NULL);
    $this->container->get('current_user')->setAccount($this->peer);
    $this->assertRefused('cannot configure', fn() => $this->fees()->saveFees($this->account(), ['fixed_fee' => '1'], NULL));
    $this->assertRefused('cannot configure', fn() => $this->fees()->release($this->account(), 'single'));
    $this->container->get('current_user')->setAccount($this->employee);
    $this->account()->set('is_default', FALSE)->set('active', FALSE)->save();
    $this->assertRefused('rchived', fn() => $this->fees()->release($this->account(), 'single'));
  }

  /**
   * A release waits for a sheet being written on the same account.
   */
  public function testReleaseWaitsForTheAccountLock(): void {
    $this->fees()->saveFees($this->account(), ['billing_type' => 'fixed_fee', 'fixed_fee' => '100'], NULL);
    $unlock = $this->holdLockAsAnotherRequest('bb_track:account:' . $this->accountId);
    try {
      $this->fees()->release($this->account(), 'single');
      self::fail('Released while a sheet write held the account.');
    }
    catch (LockContention) {
      self::assertTrue($this->account()->get('fee_released')->isEmpty());
    }
    $unlock();
    $this->fees()->release($this->account(), 'single');
    self::assertFalse($this->account()->get('fee_released')->isEmpty());
  }

  /**
   * Another project of the same customer.
   */
  private function secondProject(): ContentEntityInterface {
    $project = $this->container->get('entity_type.manager')->getStorage('bb_project')->create([
      'name' => 'Second',
      'key' => 'SECOND',
      'group_id' => $this->project->get('group_id')->target_id,
      'owner_user_id' => $this->employee->id(),
    ]);
    assert($project instanceof ContentEntityInterface);
    $project->save();
    return $project;
  }

  /**
   * Asserts the call is refused with this text.
   */
  private function assertRefused(string $message, callable $call): void {
    try {
      $call();
      self::fail("Not refused: $message");
    }
    catch (\DomainException | \InvalidArgumentException $error) {
      self::assertStringContainsString($message, $error->getMessage());
    }
  }

  /**
   * The service under test.
   */
  private function fees(): AccountFees {
    return $this->container->get('bb_track.account_fees');
  }

}
