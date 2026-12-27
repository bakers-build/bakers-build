<?php

declare(strict_types=1);

namespace Drupal\bb_track\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\bb_core\Form\DeleteDialogFormTrait;
use Drupal\bb_track\Entity\Submission;
use Drupal\bb_track\ProposalFacts;
use Drupal\bb_track\Proposals;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Confirms discarding a whole time proposal, all its weeks included.
 */
final class ProposalDiscardForm extends ConfirmFormBase {

  use DeleteDialogFormTrait;

  /**
   * Constructs the form.
   *
   * Protected and not readonly, as in WorklogDeleteForm: a POST caches this
   * form.
   */
  public function __construct(
    protected Proposals $proposals,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('bb_track.proposals'), $container->get('entity_type.manager'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_track_proposal_discard_form';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Discard this proposal?');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Discard proposal');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    $overview = WorklogOverviewDestination::fromRequest($this->getRequest());
    return $overview !== NULL
      ? Url::fromUserInput($overview)
      : Url::fromRoute('view.worklog.personal', ['user' => $this->currentUser()->id()]);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Form state.
   * @param string $submissions
   *   Submission ids joined by "_".
   */
  public function buildForm(array $form, FormStateInterface $form_state, string $submissions = ''): array {
    $ids = array_map('intval', explode('_', $submissions));
    $stored = $this->entityTypeManager->getStorage('bb_track_submission')->loadMultiple($ids);
    $own = array_filter($stored, static fn (object $submission): bool => $submission instanceof Submission && $submission->access('update'));
    if (count($own) !== count(array_unique($ids))) {
      throw new AccessDeniedHttpException();
    }
    $form_state->set('ids', $ids);
    $entries = $this->proposals->proposed($ids);
    $form = parent::buildForm($form, $form_state);
    $form['#attributes']['data-hx-boost'] = 'false';
    $form['#attributes']['autocomplete'] = 'off';
    // Its own place: no island profile covers /time/*.
    $form['messages'] = ['#type' => 'status_messages', '#weight' => -1000];
    $form['seen'] = ['#type' => 'hidden', '#value' => Proposals::digest($entries)];
    $form['description'] = $entries === []
      ? [$this->line((string) $this->t('This proposal has no proposed entries any more.'))]
      : [
        $this->line((string) $this->formatPlural(
          count($entries),
          'The 1 proposed entry (@total h, @days) is removed. Time you recorded yourself stays as it is.',
          'The @count proposed entries (@total h, @days) are removed. Time you recorded yourself stays as it is.',
          ['@total' => ProposalFacts::hours($entries), '@days' => ProposalFacts::days($entries)],
        )),
        $this->line((string) $this->t('The same activities are not proposed again.'), [
          'size' => 'meta',
          'tone' => 'light',
        ]),
      ];
    $form['actions']['submit']['#access'] = $entries !== [];
    $form['actions']['submit']['#bb_variant'] = 'danger';
    $this->attachDeleteDialog($form);
    if ($this->isDialogRequest()) {
      $form['actions']['cancel']['#props']['variant'] = 'neutral';
    }
    return $form;
  }

  /**
   * One paragraph of the dialog.
   *
   * @param string $text
   *   The text.
   * @param array<string, string> $props
   *   Further props of bb_theme:text.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function line(string $text, array $props = []): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:text',
      '#props' => ['text' => $text, 'as' => 'p'] + $props,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $form_state->setRedirectUrl($this->getCancelUrl());
    try {
      $count = $this->proposals->discard($form_state->get('ids'), (string) ($form_state->getUserInput()['seen'] ?? ''));
      $this->messenger()->addStatus($this->formatPlural($count, 'Proposal discarded: 1 proposed entry removed.', 'Proposal discarded: @count proposed entries removed.'));
    }
    catch (\RuntimeException | \DomainException $error) {
      $this->messenger()->addError($error->getMessage());
    }
  }

}
