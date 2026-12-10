<?php

declare(strict_types=1);

namespace Drupal\bb_core\Hook;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Asset\AssetQueryStringInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\Element;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * Every theme hook this module registers, because there may only be one.
 *
 * `ModuleHandler::invokeAllWith()` throws `Module bb_core should not
 * implement theme more than once` outright, so `hook_theme` is a
 * module-singleton rather than a per-concern hook — which is why this class
 * exists at all. Theme SVG asset URLs are versioned here for the same reason:
 * `file_url_alter` is a module hook.
 */
final class ThemeHooks {

  /**
   * The PNG app icon, rendered from logo.svg.
   */
  public const ICON_PNG = 'themes/custom/bb_theme/icon-192.png';

  /**
   * The apple-touch icon, rendered from logo.svg.
   */
  public const APPLE_TOUCH_ICON = 'themes/custom/bb_theme/apple-touch-icon.png';

  public function __construct(
    private readonly AssetQueryStringInterface $assetQueryString,
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
  ) {
  }

  /**
   * Registers this module's theme hooks.
   *
   * @see \Drupal\bb_core\Form\BbCreateDialogFormBase
   *
   * @return array<string, array<string, mixed>>
   *   Theme hook definitions keyed by hook name.
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'bb_create_dialog' => [
        'render element' => 'form',
      ],
      // The conductor listing's Load cell, a module template rather than a
      // front-theme component.
      'bb_conductor_utilization' => [
        'variables' => ['label' => '', 'level' => '', 'share' => NULL],
      ],
      // The HTML envelope of every outgoing mail, rendered by
      // \Drupal\bb_core\Plugin\Mail\BbHtmlMail independently of any
      // web theme.
      'bb_email' => [
        'variables' => [
          'subject' => '',
          'paragraphs' => [],
          'langcode' => 'en',
          'logo_src' => '',
        ],
      ],
    ];
  }

  /**
   * Turns the second local-task row into a right-aligned segmented control.
   *
   * The same composition as the ticket's Documents switcher: a zone whose
   * actions slot holds `bb_theme:segmented_control`. Each task's access and
   * URL cacheability carry over, since the task elements are not rendered.
   *
   * @param array<string, mixed> $variables
   *   The template variables.
   */
  #[Hook('preprocess_menu_local_tasks')]
  public function preprocessMenuLocalTasks(array &$variables): void {
    $secondary = $variables['secondary'] ?? [];
    if (!is_array($secondary) || Element::children($secondary) === []) {
      return;
    }
    $cache = CacheableMetadata::createFromRenderArray($secondary);
    $items = [];
    foreach (Element::children($secondary, TRUE) as $key) {
      $task = $secondary[$key];
      $access = $task['#access'] ?? TRUE;
      if ($access instanceof AccessResultInterface) {
        $cache->addCacheableDependency($access);
        $access = $access->isAllowed();
      }
      $url = $task['#link']['url'] ?? NULL;
      if (!$access || !$url instanceof Url) {
        continue;
      }
      $generated = $url->toString(TRUE);
      $cache->addCacheableDependency($generated);
      $items[] = [
        'label' => (string) $task['#link']['title'],
        'url' => $generated->getGeneratedUrl(),
        'active' => !empty($task['#active']),
      ];
    }
    $control = [];
    if ($items !== []) {
      $control = [
        '#type' => 'component',
        '#component' => 'bb_theme:zone',
        '#props' => ['inset' => 'none', 'gap' => 'none'],
        '#slots' => [
          'actions' => [
            '#type' => 'component',
            '#component' => 'bb_theme:segmented_control',
            '#props' => ['label' => (string) new TranslatableMarkup('Subsections'), 'items' => $items],
          ],
        ],
      ];
    }
    $cache->applyTo($control);
    $variables['secondary_control'] = $control;
  }

  /**
   * Groups complete Drupal widgets for the create-dialog presenter.
   *
   * @param array<string, mixed> $variables
   *   The template variables.
   */
  #[Hook('preprocess_bb_create_dialog')]
  public function preprocessCreateDialog(array &$variables): void {
    $form = &$variables['form'];
    $variables['regions'] = ['lead' => [], 'lines' => [], 'pills' => []];
    $variables['placed'] = ['actions'];
    $variables['lead_label'] = '';
    foreach (Element::children($form, TRUE) as $name) {
      if (!isset($form[$name]['#picker_region'])) {
        continue;
      }
      $region = $form[$name]['#picker_region'];
      if (!isset($variables['regions'][$region])) {
        $region = 'lines';
      }
      $variables['regions'][$region][$name] = $form[$name];
      $variables['placed'][] = $name;
      if ($region === 'lead') {
        $variables['lead_label'] = $form[$name]['#picker_label'];
      }
    }
  }

  /**
   * Versions the theme sprite and logo SVG URLs with the asset query token.
   *
   * Only the four exact bare theme paths are rewritten. Already queried or
   * fragmented URIs, other files, and external addresses pass through.
   *
   * @param string $uri
   *   The file URI, altered in place when it matches a versioned theme SVG.
   */
  #[Hook('file_url_alter')]
  public function fileUrlAlter(string &$uri): void {
    if (in_array($uri, [
      'themes/custom/bb_theme/dist/assets/icons/sprite.svg',
      '/themes/custom/bb_theme/dist/assets/icons/sprite.svg',
      'themes/custom/bb_theme/logo-wordmark.svg',
      '/themes/custom/bb_theme/logo-wordmark.svg',
    ], TRUE)) {
      $uri .= '?v=' . $this->assetQueryString->get();
    }
  }

  /**
   * Links the PNG and apple-touch icons in every page head.
   *
   * @param array<string, mixed> $attachments
   *   The page attachments.
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$attachments): void {
    $attachments['#attached']['html_head_link'][] = [[
      'rel' => 'icon',
      'type' => 'image/png',
      'sizes' => '192x192',
      'href' => $this->fileUrlGenerator->generateString(self::ICON_PNG),
    ],
    ];
    $attachments['#attached']['html_head_link'][] = [[
      'rel' => 'apple-touch-icon',
      'sizes' => '180x180',
      'href' => $this->fileUrlGenerator->generateString(self::APPLE_TOUCH_ICON),
    ],
    ];
  }

}
