<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbCommentInterface;
use Drupal\bb_core\Routing\BbCommentRouteProvider;
use Drupal\bb_core\Ticket\CommentReplacements;
use Drupal\bb_core\Time\BbDate;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Compact comment: event plus an accessible canonical link, no sibling nav.
 *
 * The default type `comment` is untagged. Timestamp uses the product `normal`
 * format. Body is the processed markup object so tables stay tables.
 */
#[Source(
  id: 'bb_comment_teaser',
  label: new TranslatableMarkup('[bakers.build] Comment teaser'),
  description: new TranslatableMarkup('Compact comment event that leads to the comment page.'),
  prop_types: ['slot'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_comment', label: new TranslatableMarkup('Comment'), required: TRUE),
  ],
)]
final class BbCommentTeaserSource extends SourcePluginBase implements ContainerFactoryPluginInterface {

  /**
   * Formats the created stamp in the product `normal` format.
   */
  protected BbDate $date;

  /**
   * Names the newer comment that replaced this one.
   */
  protected CommentReplacements $replacements;

  /**
   * Loads that newer comment.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->date = $container->get(BbDate::class);
    $instance->replacements = $container->get('bb_core.comment_replacements');
    $instance->entityTypeManager = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function defaultSettings(): array {
    return ['summary_band' => FALSE];
  }

  /**
   * {@inheritdoc}
   */
  public function settingsForm(array $form, FormStateInterface $form_state): array {
    $form['summary_band'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Summary band'),
      '#description' => $this->t('A summary as two clamped lines with the author beside them.'),
      '#default_value' => (bool) $this->getSetting('summary_band'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    $comment = $this->comment();
    if ($comment === NULL || $comment->isNew() || !$comment->access('view')) {
      return [];
    }
    $type = (string) $comment->get('type')->value;
    $props = array_filter([
      'author_name' => (string) $comment->get('author_name')->value,
      'author_initials' => (string) $comment->get('author_initials')->value,
      'author_color' => (string) $comment->get('author_color')->value,
      'tag' => $type !== 'comment' ? $type : '',
      'body' => $comment->get('body')->processed,
    ], static fn (mixed $value): bool => $value !== '' && $value !== NULL);
    // The summary band shows a summary compact; every list shows it whole.
    if ($type === 'summary' && $this->getSetting('summary_band')) {
      $props += ['clamp' => TRUE, 'clamp_lines' => 2, 'lead_inline' => TRUE];
    }
    if (!$this->getSetting('summary_band')) {
      // A list of comments draws each entry plain, as the design does.
      $props['plain'] = TRUE;
      $props += $this->replacedProps($comment);
    }
    $time = $this->date->time($comment->getCreatedTime());
    $props += [
      'timestamp' => $time['#props']['label'],
      'datetime' => $time['#props']['datetime'],
      'timestamp_title' => $time['#props']['title'],
    ];
    // The entry itself leads to the comment page.
    $props += [
      'url' => $comment->toUrl()->toString(),
      'url_label' => BbCommentRouteProvider::title($comment),
    ];
    $build = [
      'event' => [
        '#type' => 'component',
        '#component' => 'bb_theme:event',
        '#props' => $props,
      ],
    ];
    CacheableMetadata::createFromRenderArray($build)
      ->addCacheableDependency($comment)
      ->addCacheContexts(['user'])
      ->merge(CacheableMetadata::createFromRenderArray($time))
      ->applyTo($build);
    return $build;
  }

  /**
   * The link to the newer version, when the reader may see one.
   *
   * @return array{replaced_by_url?: string}
   *   Empty for a current comment.
   */
  private function replacedProps(BbCommentInterface $comment): array {
    // Saving or deleting the successor clears this comment's cache tag.
    $successor = $this->replacements->successors($comment->getTicketId() ?? 0)[$comment->id()] ?? NULL;
    $newer = $successor === NULL ? NULL : $this->entityTypeManager->getStorage('bb_comment')->load($successor);
    return $newer === NULL ? [] : ['replaced_by_url' => $newer->toUrl()->toString()];
  }

  /**
   * The comment this display is rendering, or NULL off a comment.
   */
  private function comment(): ?BbCommentInterface {
    try {
      $entity = $this->getContextValue('entity');
    }
    catch (\Exception) {
      return NULL;
    }
    return $entity instanceof BbCommentInterface ? $entity : NULL;
  }

}
