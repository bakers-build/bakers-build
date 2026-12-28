<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * A save reports through the messenger and the page's one messages place.
 *
 * Guards the removals that make it one mechanism: the Members outcome pair,
 * its message type, the per-form messages places and the per-list messages
 * blocks. A removal nothing guards grows back.
 *
 * @see web/themes/custom/bb_theme/designbook/design-system/action-pattern.md
 */
#[Group('bb_core')]
final class SaveOutcomeContractTest extends UnitTestCase {

  /**
   * The files allowed a full `status_messages` element, relative to the root.
   *
   * The page's place, and the /time forms no island profile covers.
   */
  private const array MESSAGES_PLACES = [
    'web/modules/custom/island/src/Plugin/Island/Messages.php',
    'web/modules/custom/bb_track/src/Form/WorklogForm.php',
    'web/modules/custom/bb_track/src/Form/WorklogDeleteForm.php',
    'web/modules/custom/bb_track/src/Form/WorklogWeekRowForm.php',
    'web/modules/custom/bb_track/src/Form/WorklogCellForm.php',
    'web/modules/custom/bb_track/src/Form/ProposalDiscardForm.php',
  ];

  /**
   * No code keeps the Members-only outcome mechanisms.
   */
  public function testTheMembersOnlyMechanismsAreGone(): void {
    $hits = $this->grep('/data-members-(?:focus|announce)|RESULT_MESSAGE_TYPE|bb_members_dialog_result|drupal\.announce/');
    self::assertSame([], $hits);
  }

  /**
   * Only the allowed files build a full messages place.
   */
  public function testNoFormBuildsItsOwnMessagesPlace(): void {
    $hits = array_diff($this->grep("/'#type' => 'status_messages'/"), self::MESSAGES_PLACES);
    self::assertSame([], array_values($hits));
  }

  /**
   * No list or display places a messages block of its own.
   */
  public function testNoConfigPlacesMessagesBlock(): void {
    $hits = [];
    foreach (array_merge(glob($this->repository() . '/config/sync/*.yml') ?: [], glob($this->repository() . '/recipes/*/config/*.yml') ?: []) as $file) {
      if (str_contains((string) file_get_contents($file), 'system_messages_block')) {
        $hits[] = substr($file, strlen($this->repository()) + 1);
      }
    }
    self::assertSame([], $hits);
  }

  /**
   * Both shell homes place the messages island above the page content.
   */
  public function testTheShellPlacesMessagesAboveTheContent(): void {
    foreach (['config/sync', 'recipes/bakers/config'] as $home) {
      $placements = Yaml::parseFile($this->repository() . "/$home/island.profile.bb_shell.yml")['placements'];
      self::assertSame('messages', $placements['shell_messages']['plugin_id'] ?? NULL, $home);
      self::assertSame('content', $placements['shell_messages']['slot'], $home);
      self::assertTrue($placements['shell_messages']['enabled'], $home);
      self::assertLessThan($placements['shell_content_island']['weight'], $placements['shell_messages']['weight'], $home);
    }
  }

  /**
   * The repository root, above Drupal's web root.
   */
  private function repository(): string {
    return dirname($this->root);
  }

  /**
   * Custom code files matching a pattern, outside tests.
   *
   * @return array<int, string>
   *   Paths relative to the root.
   */
  private function grep(string $pattern): array {
    $hits = [];
    $scanned = 0;
    foreach (['web/modules/custom', 'web/themes/custom'] as $dir) {
      $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->repository() . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
      foreach ($files as $file) {
        $path = substr($file->getPathname(), strlen($this->repository()) + 1);
        if (!preg_match('/\.(php|module|theme|js|yml|twig)$/', $path) || preg_match('#/(tests|node_modules|dist|designbook)/#', $path)) {
          continue;
        }
        $scanned++;
        if (preg_match($pattern, (string) file_get_contents($file->getPathname()))) {
          $hits[] = $path;
        }
      }
    }
    self::assertGreaterThan(100, $scanned, 'the scan reached the custom code');
    return $hits;
  }

}
