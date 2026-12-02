<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\views\argument;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbCommentInterface;
use Drupal\views\Attribute\ViewsArgument;
use Drupal\views\Plugin\views\argument\ArgumentPluginBase;
use Drupal\views\Plugin\views\query\Sql;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Comments before or after the argument comment, by (created, id).
 *
 * The display's sort picks the nearest one; together with the ticket argument
 * this is the comment's previous or next neighbour.
 */
#[ViewsArgument(
  id: 'bb_comment_neighbor',
)]
final class BbCommentNeighbor extends ArgumentPluginBase {

  /**
   * Loads the argument comment.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = new static($configuration, $plugin_id, $plugin_definition);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The option defaults.
   */
  protected function defineOptions() {
    $options = parent::defineOptions();
    $options['direction'] = ['default' => 'before'];
    return $options;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function buildOptionsForm(&$form, FormStateInterface $form_state): void {
    parent::buildOptionsForm($form, $form_state);
    $form['direction'] = [
      '#type' => 'radios',
      '#title' => new TranslatableMarkup('Neighbours'),
      '#options' => [
        'before' => new TranslatableMarkup('Before the comment'),
        'after' => new TranslatableMarkup('After the comment'),
      ],
      '#default_value' => $this->options['direction'],
    ];
  }

  /**
   * {@inheritdoc}
   *
   * @param bool $group_by
   *   Unused: the parent's signature.
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  public function query($group_by = FALSE): void {
    // A neighbour condition that cannot apply must not list every comment.
    if (!$this->query instanceof Sql) {
      throw new \LogicException('bb_comment_neighbor needs the SQL query plugin.');
    }
    $this->ensureMyTable();
    $comment = $this->entityTypeManager->getStorage('bb_comment')->load($this->argument);
    if (!$comment instanceof BbCommentInterface) {
      $this->query->addWhereExpression('0', '1 = 0');
      return;
    }
    $operator = $this->options['direction'] === 'after' ? '>' : '<';
    $table = $this->tableAlias;
    $this->query->addWhereExpression(
      '0',
      "$table.created $operator :bb_neighbor_created"
      . " OR ($table.created = :bb_neighbor_created AND $table.id $operator :bb_neighbor_id)",
      [
        ':bb_neighbor_created' => $comment->getCreatedTime(),
        ':bb_neighbor_id' => (int) $comment->id(),
      ],
    );
  }

}
