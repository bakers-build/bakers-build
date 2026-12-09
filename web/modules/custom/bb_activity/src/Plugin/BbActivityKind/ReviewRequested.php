<?php

declare(strict_types=1);

namespace Drupal\bb_activity\Plugin\BbActivityKind;

use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_activity\Activity\ActivityKindBase;
use Drupal\bb_activity\Activity\FeedMessage;
use Drupal\bb_activity\Activity\MailMessage;
use Drupal\bb_activity\Attribute\BbActivityKind;
use Drupal\bb_activity\Entity\BbActivity;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Ticket\ReadyToTestLabel;

/**
 * A ticket's reviewers are asked to test it.
 *
 * When the ticket gains the `ready-to-test` label, one row lists every
 * reviewer; while it has the label, one row per save lists the reviewers
 * added by it. Reviewers added before the ticket is ready, and removals,
 * record nothing.
 */
#[BbActivityKind(
  id: ReviewRequested::ID,
  label: new TranslatableMarkup('Review requested'),
  weight: 40,
  triggers: ['bb_ticket:insert', 'bb_ticket:update'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_ticket', new TranslatableMarkup('Ticket')),
    'original' => new EntityContextDefinition('entity:bb_ticket', new TranslatableMarkup('Stored ticket'), required: FALSE),
  ],
  mail: TRUE,
  mail_label: new TranslatableMarkup('Review requested'),
  mail_description: new TranslatableMarkup('A ticket you review is ready for you to test.'),
)]
final class ReviewRequested extends ActivityKindBase {

  public const ID = 'review_requested';

  /**
   * {@inheritdoc}
   */
  public function record(): ?BbActivity {
    $ticket = $this->contextEntity();
    if (!ReadyToTestLabel::has($ticket)) {
      return NULL;
    }
    $original = $this->getContextValue('original');
    // Every reviewer is new to a ticket that just became ready.
    $added = $original instanceof BbTicketInterface && ReadyToTestLabel::has($original)
      ? array_values(array_diff(self::reviewers($ticket), self::reviewers($original)))
      : self::reviewers($ticket);
    return $added === [] ? NULL : $this->save($ticket, ['accounts' => $added]);
  }

  /**
   * {@inheritdoc}
   */
  public function messages(BbActivity $activity, AccountInterface $reader, string $langcode): array {
    $names = $this->accountNames($activity, $reader);
    $feed = new FeedMessage('review', 'requested a review' . ($names !== [] ? ' from ' . implode(', ', $names) : ''), role: 'human');
    $ticket = $activity->get('ticket_id')->entity;
    if (!$ticket instanceof BbTicketInterface) {
      return [$feed];
    }
    $options = ['langcode' => $langcode];
    return [
      $feed,
      new MailMessage(
        $this->t('Ready for you to test: @title', ['@title' => $ticket->label()], $options),
        // The Testing tab sits below the ticket's own address.
        $this->t('Test it with the instructions on the Testing tab: @url', [
          '@url' => $ticket->toUrl('canonical', ['absolute' => TRUE])->toString() . '/testing',
        ], $options),
      ),
    ];
  }

  /**
   * A ticket's reviewers, uid 0 excluded.
   *
   * @return list<int>
   *   Account IDs, in stored order.
   */
  private static function reviewers(BbTicketInterface $ticket): array {
    $uids = array_map(static fn (array $item): int => (int) ($item['target_id'] ?? 0), $ticket->get('reviewers')->getValue());
    return array_values(array_unique(array_filter($uids, static fn (int $uid): bool => $uid > 0)));
  }

}
