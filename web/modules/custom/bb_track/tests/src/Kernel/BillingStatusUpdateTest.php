<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\bb_track\Entity\Worklog;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The update hook fills the billing status of existing worklogs.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class BillingStatusUpdateTest extends WorkTimeTestBase {

  use BillingSheetFixtureTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_track_billing_sheet');
  }

  /**
   * Open, draft and billed rows get their status, also when run twice.
   */
  public function testUpdateFillsStatusFromSheets(): void {
    $open = $this->worklog('2026-08-04');
    $draft = $this->worklog('2026-08-05');
    $billed = $this->worklog('2026-08-06');
    $this->sheets()->bill($this->sheets()->create($this->account(), '2026-08-06', '2026-08-06', [$billed->uuid()], NULL), 'INV-1');
    $this->sheets()->create($this->account(), '2026-08-05', '2026-08-05', [$draft->uuid()], NULL);
    // As stored before the field existed: every row has the initial value.
    $this->container->get('database')->update('bb_track_worklog')->fields(['billing_status' => 'open'])->execute();
    $this->container->get('module_handler')->loadInclude('bb_track', 'install');
    foreach ([1, 2] as $run) {
      bb_track_update_11002();
      $stored = array_map($this->billingStatus(...), [$open, $draft, $billed]);
      self::assertSame(['open', 'draft', 'billed'], $stored, "Run $run");
    }
  }

  /**
   * The stored billing status.
   *
   * @phpstan-impure
   */
  private function billingStatus(Worklog $entry): ?string {
    $fresh = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->loadUnchanged($entry->id());
    assert($fresh instanceof Worklog);
    return $fresh->get('billing_status')->value;
  }

}
