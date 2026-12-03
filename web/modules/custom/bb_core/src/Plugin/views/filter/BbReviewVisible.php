<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\views\filter;

use Drupal\Core\Session\AccountInterface;
use Drupal\views\Attribute\ViewsFilter;
use Drupal\views\Plugin\views\filter\FilterPluginBase;
use Drupal\views\Plugin\views\query\Sql;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Keeps the reviews the viewer may see on a ticket they may already view.
 *
 * Published reviews, the viewer's own drafts, and the submitted and rejected
 * ones on tickets assigned to the viewer. It replaces query access on the
 * `reviews` display, because a guest reviewer without a team may read the
 * ticket but has no project in the read scope.
 */
#[ViewsFilter('bb_review_visible')]
final class BbReviewVisible extends FilterPluginBase {

  /**
   * The viewer.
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
  public function canExpose(): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function query(): void {
    // An access filter that cannot apply must not silently widen the list.
    if (!$this->query instanceof Sql) {
      throw new \LogicException('bb_review_visible needs the SQL query plugin.');
    }
    $this->ensureMyTable();
    $table = $this->tableAlias;
    $this->query->addWhereExpression(
      $this->options['group'],
      "$table.status = 1"
      . " OR ($table.status = 0 AND $table.author = :bb_review_uid)"
      . " OR ($table.status = 0 AND $table.review_state IN (:bb_review_states[])"
      . " AND $table.ticket_id IN (SELECT id FROM {bb_ticket} WHERE assignee_user_id = :bb_review_uid))",
      [
        ':bb_review_uid' => (int) $this->currentUser->id(),
        ':bb_review_states[]' => ['submitted', 'rejected'],
      ],
    );
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string>
   *   The cache contexts.
   */
  public function getCacheContexts(): array {
    return [...parent::getCacheContexts(), 'user'];
  }

}
