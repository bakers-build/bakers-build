<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Tests\bb_core\Kernel\PublishedKeyUpdateTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The update hook makes the accounts' switch the published key.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class AccountPublishedUpdateTest extends WorkTimeTestBase {

  use PublishedKeyUpdateTrait;

  /**
   * Active and archived accounts stay so; one without a value is archived.
   */
  public function testPublishedKeyUpdate(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_track_account');
    $ids = [];
    foreach (['on', 'off', 'none'] as $name) {
      $account = $storage->create(['name' => $name, 'project_id' => $this->project->id()]);
      $account->save();
      $ids[] = (int) $account->id();
    }
    $this->container->get('module_handler')->loadInclude('bb_track', 'install');
    $this->assertPublishedKeyUpdate('bb_track_account', 'active', $ids, static fn () => bb_track_update_11005());
  }

}
