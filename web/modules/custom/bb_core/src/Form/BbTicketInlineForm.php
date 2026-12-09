<?php

declare(strict_types=1);

namespace Drupal\bb_core\Form;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * Edits a ticket's title, description and acceptance criteria in place.
 *
 * The detail page swaps its main column for this form; without JavaScript it
 * is a page of its own. Acceptance criteria are not a ticket field: a changed
 * text is published as a new `acceptance` comment, so the history stays.
 */
final class BbTicketInlineForm extends BbContentEntityFormBase {

  /**
   * The comment type the acceptance criteria are published as.
   */
  private const ACCEPTANCE = 'acceptance';

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    // Loaded into the page by htmx, saved by a native round trip: the address
    // without htmx's transport keys, and no boosted submit.
    $form['#action'] = Url::fromRoute('entity.bb_ticket.inline_form', $this->entity->toUrl()->getRouteParameters())->toString();
    $form['#attributes']['data-hx-boost'] = 'false';
    $form['acceptance'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Acceptance criteria'),
      '#rows' => 6,
      '#default_value' => $this->acceptanceText(),
      '#access' => $this->mayPublishAcceptance(),
      '#weight' => 2,
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  protected function actions(array $form, FormStateInterface $form_state): array {
    $ticket = $this->getEntity();
    assert($ticket instanceof BbTicketInterface);
    $actions = parent::actions($form, $form_state);
    $actions['submit']['#value'] = $this->t('Save changes');
    unset($actions['delete']);
    $actions['cancel'] = [
      '#type' => 'component',
      '#component' => 'bb_theme:button',
      '#props' => [
        'variant' => 'neutral',
        'label' => (string) $this->t('Cancel'),
        'href' => $ticket->toUrl()->toString(),
      ],
      '#weight' => 10,
    ];
    return $actions;
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $result = parent::save($form, $form_state);
    $text = trim((string) $form_state->getValue('acceptance', ''));
    if ($this->mayPublishAcceptance() && $text !== '' && $text !== trim($this->acceptanceText())) {
      $comment = $this->entityTypeManager->getStorage('bb_comment')->create([
        'ticket_id' => $this->entity->id(),
        'author' => $this->currentUser()->id(),
        'type' => self::ACCEPTANCE,
        'body' => ['value' => $text, 'format' => 'bb_rich'],
      ]);
      if (!$comment instanceof ContentEntityInterface) {
        return $result;
      }
      // The comment's own constraints (write scope, size) decide.
      $violations = $comment->validate();
      if ($violations->count() > 0) {
        $this->messenger()->addError((string) $violations->get(0)->getMessage());
        return $result;
      }
      $comment->save();
    }
    return $result;
  }

  /**
   * The newest published acceptance criteria the reader may view.
   */
  private function acceptanceText(): string {
    $storage = $this->entityTypeManager->getStorage('bb_comment');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('ticket_id', $this->entity->id())
      ->condition('status', 1)
      ->condition('type', self::ACCEPTANCE)
      ->sort('created', 'DESC')
      ->sort('id', 'DESC')
      ->range(0, 1)
      ->execute();
    $comment = $ids === [] ? NULL : $storage->load(reset($ids));
    return $comment instanceof ContentEntityInterface ? (string) $comment->get('body')->value : '';
  }

  /**
   * Whether the visitor may publish acceptance criteria as a comment.
   */
  private function mayPublishAcceptance(): bool {
    return $this->entityTypeManager->getAccessControlHandler('bb_comment')
      ->createAccess('bb_comment', $this->currentUser());
  }

}
