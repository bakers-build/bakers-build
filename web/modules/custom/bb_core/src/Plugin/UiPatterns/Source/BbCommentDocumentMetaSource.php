<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbCommentInterface;
use Drupal\bb_core\Ticket\TicketDocuments;
use Drupal\bb_core\Time\BbDate;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A document's meta line: "Latest spec · Maya · 3 days ago" and Open full.
 *
 * The `bb_comment.document` mapping's first node, in Drupal.
 */
#[Source(
  id: 'bb_comment_document_meta',
  label: new TranslatableMarkup('[bakers.build] Document meta line'),
  description: new TranslatableMarkup('"Latest <kind> · author · age" beside an Open full link.'),
  prop_types: ['slot'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_comment', label: new TranslatableMarkup('Comment'), required: TRUE),
  ],
)]
final class BbCommentDocumentMetaSource extends SourcePluginBase implements ContainerFactoryPluginInterface {

  /**
   * Formats the age.
   */
  protected BbDate $date;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->date = $container->get(BbDate::class);
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    $comment = $this->getContextValue('entity');
    if (!$comment instanceof BbCommentInterface || $comment->isNew() || !$comment->access('view')) {
      return [];
    }
    $type = (string) $comment->get('type')->value;
    $kind = (string) (TicketDocuments::labels()[$type] ?? $type);
    $age = $this->date->age($comment->getCreatedTime());
    $build = [
      '#type' => 'component',
      '#component' => 'bb_theme:zone',
      '#props' => [
        'inset' => 'none',
        'gap' => 'sm',
        'columns' => 1,
        'description' => implode(' · ', array_filter([
          (string) new TranslatableMarkup('Latest @kind', ['@kind' => mb_strtolower($kind)]),
          (string) $comment->get('author_name')->value,
          (string) $age['#props']['label'],
        ])),
      ],
      '#slots' => [
        'actions' => [
          '#type' => 'component',
          '#component' => 'bb_theme:link-group',
          '#props' => [
            'links' => [
              [
                'url' => $comment->toUrl()->toString(),
                'title' => (string) new TranslatableMarkup('Open full'),
                'target' => '_self',
                'kind' => 'doc',
              ],
            ],
          ],
        ],
      ],
    ];
    CacheableMetadata::createFromRenderArray($age)
      ->addCacheableDependency($comment)
      ->addCacheContexts(['user'])
      ->applyTo($build);
    return $build;
  }

}
