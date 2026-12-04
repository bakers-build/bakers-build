<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Every page head links the PNG app icon and the apple-touch icon.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class AppIconHeadLinksTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'field', 'filter', 'og',
    'island', 'bb_core',
  ];

  /**
   * An anonymous page carries both icon links with generated URLs.
   */
  public function testHeadLinks(): void {
    $links = array_column($this->pageAttachments()['#attached']['html_head_link'] ?? [], 0);
    $urls = $this->container->get('file_url_generator');

    self::assertContains([
      'rel' => 'icon',
      'type' => 'image/png',
      'sizes' => '192x192',
      'href' => $urls->generateString('themes/custom/bb_theme/icon-192.png'),
    ], $links);
    self::assertContains([
      'rel' => 'apple-touch-icon',
      'sizes' => '180x180',
      'href' => $urls->generateString('themes/custom/bb_theme/apple-touch-icon.png'),
    ], $links);
  }

  /**
   * The attachments the modules add to a page.
   *
   * @return array<string, mixed>
   *   The page attachments.
   */
  private function pageAttachments(): array {
    $attachments = [];
    $this->container->get('module_handler')->invokeAllWith('page_attachments', function (callable $hook) use (&$attachments): void {
      $hook($attachments);
    });
    return $attachments;
  }

}
