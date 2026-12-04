<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Form\BbReviewCommentForm;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The Reviews zone's Write a review action, for viewers who may write one.
 */
#[Source(
  id: 'bb_review_write',
  label: new TranslatableMarkup('[bakers.build] Write a review'),
  description: new TranslatableMarkup('Opens the review form of the ticket, when the viewer may write a review.'),
  prop_types: ['slot'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_ticket', label: new TranslatableMarkup('Ticket'), required: TRUE),
  ],
)]
final class BbReviewWriteSource extends SourcePluginBase implements ContainerFactoryPluginInterface {

  /**
   * The current account.
   */
  protected AccountInterface $currentUser;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->currentUser = $container->get('current_user');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    try {
      $ticket = $this->getContextValue('entity');
    }
    catch (\Exception) {
      return [];
    }
    if (!$ticket instanceof BbTicketInterface) {
      return [];
    }
    $write = Url::fromRoute('entity.bb_comment.review_add', $ticket->toUrl()->getRouteParameters());
    $access = $write->access($this->currentUser, TRUE);
    $build = [];
    if ($access->isAllowed()) {
      $build['write'] = BbReviewCommentForm::dialogTrigger((string) $this->t('Write a review'), $write);
    }
    CacheableMetadata::createFromObject($ticket)->addCacheableDependency($access)->applyTo($build);
    return $build;
  }

}
