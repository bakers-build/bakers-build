<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbCommentInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Workflow\TypeWorkflows;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;

/**
 * The owning ticket's state and link for the comment inspector.
 *
 * Returns SDC render arrays only. Previous and next comments are the
 * ticket_comments view's previous and next displays.
 */
#[Source(
  id: 'bb_comment_context',
  label: new TranslatableMarkup('[bakers.build] Comment context'),
  description: new TranslatableMarkup('Owning ticket of the comment for the canonical inspector.'),
  prop_types: ['slot'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_comment', label: new TranslatableMarkup('Comment'), required: TRUE),
  ],
)]
final class BbCommentContextSource extends SourcePluginBase {

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    $comment = $this->comment();
    if ($comment === NULL) {
      return [];
    }
    $ticket = $comment->getTicket();
    $cache = CacheableMetadata::createFromRenderArray([])
      ->addCacheableDependency($comment)
      ->addCacheContexts(['user']);
    $build = [];
    if (!$ticket instanceof BbTicketInterface) {
      $cache->applyTo($build);
      return $build;
    }
    $ticket_access = $ticket->access('view', NULL, TRUE);
    $cache->addCacheableDependency($ticket)->addCacheableDependency($ticket_access);
    if ($ticket_access->isAllowed()) {
      $build = array_filter(['ticket' => $this->ticketZone($ticket)]);
    }
    $cache->applyTo($build);
    return $build;
  }

  /**
   * Ticket badge and canonical link.
   *
   * @return array<string, mixed>
   *   The ticket zone, or empty.
   */
  private function ticketZone(BbTicketInterface $ticket): array {
    $access = $ticket->access('view', NULL, TRUE);
    if (!$access->isAllowed()) {
      return [];
    }
    $state = (string) ($ticket->get('state')->value ?? '');
    $label = $ticket->getIdentifier() !== '' ? $ticket->getIdentifier() : (string) $ticket->label();
    $content = [
      'badge' => [
        '#type' => 'component',
        '#component' => 'bb_theme:badge',
        '#props' => [
          'label' => $state !== '' ? $state : $label,
          'tone' => $this->ticketTone($ticket, $state),
          'dot' => TRUE,
        ],
      ],
      'link' => [
        '#type' => 'component',
        '#component' => 'bb_theme:link-group',
        '#props' => [
          'label' => (string) $this->t('Ticket'),
          'links' => [
            [
              'url' => $ticket->toUrl()->toString(),
              'title' => $label,
              'target' => '_self',
            ],
          ],
        ],
      ],
    ];
    $build = $this->zone((string) $this->t('Ticket'), $content);
    CacheableMetadata::createFromRenderArray($build)
      ->addCacheableDependency($ticket)
      ->addCacheableDependency($access)
      ->applyTo($build);
    return $build;
  }

  /**
   * Badge tone from the ticket workflow phase.
   */
  private function ticketTone(BbTicketInterface $ticket, string $state): string {
    $workflow = $ticket->getWorkflow();
    if ($workflow === '' || $state === '') {
      return 'neutral';
    }
    try {
      return match (TypeWorkflows::phase($workflow, $state)) {
        'running' => 'running',
        'prepare' => 'lease',
        default => 'neutral',
      };
    }
    catch (\LogicException) {
      return 'neutral';
    }
  }

  /**
   * A zone whose content is the given render array.
   *
   * @param string $heading
   *   The zone heading.
   * @param array<string, mixed> $content
   *   The body.
   *
   * @return array<string, mixed>
   *   The zone.
   */
  private function zone(string $heading, array $content): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:zone',
      '#props' => ['inset' => 'none', 'gap' => 'sm', 'columns' => 1],
      '#slots' => [
        'heading' => ['#plain_text' => $heading],
        'content' => $content,
      ],
    ];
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
