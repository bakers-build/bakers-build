<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbTerm;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Ticket\ReadyToTestLabel;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * What a listed reviewer has to do on this ticket, and how to answer.
 *
 * Shown only to the ticket's reviewers.
 */
#[Source(
  id: 'bb_ticket_reviewer_panel',
  label: new TranslatableMarkup('[bakers.build] Reviewer panel'),
  description: new TranslatableMarkup('For a listed reviewer: what is due, the merge request, the Testing tab and how to answer.'),
  prop_types: ['slot'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_ticket', label: new TranslatableMarkup('Ticket'), required: TRUE),
  ],
)]
final class BbTicketReviewerPanelSource extends SourcePluginBase implements ContainerFactoryPluginInterface {

  /**
   * Labels under which a reviewer also confirms the verdict and the merge.
   */
  private const GATED_LABELS = ['human-review', 'human-accept'];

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
   * What a submitted review does and does not do, said the same everywhere.
   */
  public static function answerRule(): TranslatableMarkup {
    return new TranslatableMarkup('A submitted review publishes your findings once the assignee chooses Accept; it confirms no verdict and authorizes no merge. Those are a ticket comment newer than the verdict.');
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
    $build = [];
    $reviewers = array_column($ticket->get('reviewers')->getValue(), 'target_id');
    if (in_array((string) $this->currentUser->id(), array_map('strval', $reviewers), TRUE)) {
      $mr = $this->newestMergeRequest($ticket);
      $build = [
        '#type' => 'component',
        '#component' => 'bb_theme:zone',
        '#props' => ['inset' => 'none', 'gap' => 'sm', 'columns' => 1],
        '#slots' => [
          'heading' => ['#plain_text' => (string) $this->t('Your review')],
          'content' => [
            $this->note((string) $this->t('Due'), $this->text($this->isGated($ticket)
              ? (string) $this->t('Test the result. Confirm the verdict and authorize the merge in a ticket comment.')
              : (string) $this->t('Test the result.'))),
            $this->note((string) $this->t('Version'), $mr === NULL
              ? $this->text((string) $this->t('Merge request not available'))
              : $this->text($mr['title'], $mr['uri'])),
            // The Testing tab opens only while the ticket is ready to test.
            ...(ReadyToTestLabel::has($ticket) ? [$this->note((string) $this->t('Where'), $this->text((string) $this->t('Testing tab: steps, preview and login'), ReadyToTestLabel::testingUrl($ticket)))] : []),
            $this->note((string) $this->t('How to answer'), $this->text((string) self::answerRule()), 'attention'),
          ],
        ],
      ];
    }
    CacheableMetadata::createFromObject($ticket)->addCacheContexts(['user'])->applyTo($build);
    return $build;
  }

  /**
   * Whether a human-review or human-accept label gates the ticket.
   */
  private function isGated(BbTicketInterface $ticket): bool {
    $keys = array_map(static fn (string $name): string => BbTerm::keyOf($name), self::GATED_LABELS);
    foreach ($ticket->get('labels')->referencedEntities() as $term) {
      if (in_array($term->get('key')->value, $keys, TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The last merge request link the reader may see, or NULL.
   *
   * @return array{uri: string, title: string}|null
   *   The link.
   */
  private function newestMergeRequest(BbTicketInterface $ticket): ?array {
    $links = $ticket->get('links')->access('view') ? $ticket->get('links')->getValue() : [];
    $found = NULL;
    foreach ($links as $link) {
      // As BbTicketResultSource: a GitHub pull or a GitLab merge request.
      if (preg_match('#/(pull|merge_requests)/\d+#', (string) ($link['uri'] ?? '')) === 1) {
        $found = ['uri' => (string) $link['uri'], 'title' => (string) ($link['title'] ?: $link['uri'])];
      }
    }
    return $found;
  }

  /**
   * One note with a lead.
   *
   * @param string $lead
   *   The lead.
   * @param array<string, mixed> $body
   *   The body render array.
   * @param string $tone
   *   The note tone.
   *
   * @return array<string, mixed>
   *   The `bb_theme:note` render array.
   */
  private function note(string $lead, array $body, string $tone = 'neutral'): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:note',
      '#props' => ['lead' => $lead, 'tone' => $tone],
      '#slots' => ['body' => $body],
    ];
  }

  /**
   * A text part, a link when it has an address.
   *
   * @return array<string, mixed>
   *   The `bb_theme:text` render array.
   */
  private function text(string $text, ?string $href = NULL): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:text',
      '#props' => ['text' => $text, 'as' => 'span', 'size' => 'meta'] + ($href === NULL ? [] : ['href' => $href]),
    ];
  }

}
