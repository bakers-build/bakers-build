<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbCommentInterface;
use Drupal\bb_core\Form\BbReviewCommentForm;
use Drupal\bb_core\Form\ReviewStateTransitionForm;
use Drupal\bb_core\Time\BbDate;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * One review row: who wrote it and when, then its state widget.
 *
 * The row of the `ticket_comments:reviews` view, in the `review_entry` mode.
 */
#[Source(
  id: 'bb_review_entry',
  label: new TranslatableMarkup('[bakers.build] Review entry'),
  description: new TranslatableMarkup('A review with its author, time, state widget and Edit draft.'),
  prop_types: ['slot'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_comment', label: new TranslatableMarkup('Review'), required: TRUE),
  ],
)]
final class BbReviewEntrySource extends SourcePluginBase implements ContainerFactoryPluginInterface {

  /**
   * The current account.
   */
  protected AccountInterface $currentUser;

  /**
   * Builds the review's state widget.
   */
  protected FormBuilderInterface $formBuilder;

  /**
   * Formats the review's time.
   */
  protected BbDate $date;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->currentUser = $container->get('current_user');
    $instance->formBuilder = $container->get('form_builder');
    $instance->date = $container->get(BbDate::class);
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * The time is the one the current state was reached at: saved for a draft,
   * submitted, or decided. A draft adds Edit draft beside the widget.
   */
  public function getPropValue(): mixed {
    try {
      $review = $this->getContextValue('entity');
    }
    catch (\Exception) {
      return [];
    }
    if (!$review instanceof BbCommentInterface) {
      return [];
    }
    $state = (string) $review->get('review_state')->value;
    $author = $review->get('author')->entity;
    $known = $author !== NULL && $author->access('view label', $this->currentUser);
    $time = match ($state) {
      'draft' => $review->get('changed')->value,
      'submitted' => $review->get('submitted_at')->value,
      default => $review->get('decided_at')->value,
    } ?? $review->get('created')->value;
    $controls = ['widget' => $this->formBuilder->getForm(ReviewStateTransitionForm::forReview($review))];
    if ($state === 'draft' && $review->access('update', $this->currentUser)) {
      $controls['edit'] = BbReviewCommentForm::dialogTrigger((string) $this->t('Edit draft'), $this->reviewFormUrl($review));
    }
    $build = [
      '#type' => 'component',
      '#component' => 'bb_theme:zone',
      '#props' => [
        'inset' => 'none',
        'gap' => 'sm',
        'columns' => 1,
        'attributes' => ['data-bakers-review' => $state],
      ],
      '#slots' => [
        'content' => [
          'author' => [
            '#type' => 'component',
            '#component' => 'bb_theme:person',
            '#props' => [
              'variant' => 'full',
              'size' => 'sm',
              'display_name' => $known ? (string) $author->label() : (string) $this->t('Unknown author'),
              'initials' => $known ? (string) $review->get('author_initials')->value : '?',
              'color' => $known ? (string) $review->get('author_color')->value : 'offline',
            ] + $this->subtitle((int) $time),
          ],
          'controls' => [
            '#type' => 'component',
            '#component' => 'bb_theme:zone',
            '#props' => ['inset' => 'none', 'gap' => 'sm', 'direction' => 'row'],
            '#slots' => ['content' => $controls],
          ],
        ],
      ],
    ];
    // The widget's transitions and Edit draft depend on who is looking.
    CacheableMetadata::createFromObject($review)->addCacheContexts(['user'])->applyTo($build);
    return $build;
  }

  /**
   * The person's subtitle props for the review's time.
   *
   * @return array{subtitle: string, subtitle_datetime: string, subtitle_title: string}
   *   The label and its exact instant.
   */
  private function subtitle(int $timestamp): array {
    $time = $this->date->cell($timestamp);
    return [
      'subtitle' => $time['label'],
      'subtitle_datetime' => $time['datetime'],
      'subtitle_title' => $time['title'],
    ];
  }

  /**
   * The review's form, in its ticket's workspace.
   */
  private function reviewFormUrl(BbCommentInterface $review): Url {
    $ticket = $review->get('ticket_id')->entity;
    return Url::fromRoute('entity.bb_comment.review_form', [
      'bb_workspace' => $ticket?->toUrl()->getRouteParameters()['bb_workspace'] ?? NULL,
      'bb_comment' => $review->id(),
    ]);
  }

}
