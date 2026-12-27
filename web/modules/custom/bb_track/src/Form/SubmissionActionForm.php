<?php

declare(strict_types=1);

namespace Drupal\bb_track\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\bb_track\Entity\Submission;
use Drupal\bb_track\Proposals;
use Drupal\bb_track\WorkTimeMutation;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Discard for the week's AI proposal, Submit for its drafts; own ones only.
 */
final class SubmissionActionForm extends FormBase {

  /**
   * Discards proposals.
   */
  protected Proposals $proposals;

  /**
   * Runs an action on all its submissions or on none.
   */
  protected WorkTimeMutation $mutation;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = new static();
    $form->proposals = $container->get('bb_track.proposals');
    $form->mutation = $container->get('bb_track.mutation');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_track_submission_actions';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Form state.
   * @param list<\Drupal\bb_track\Entity\Submission> $submissions
   *   Submissions the page offers actions for.
   */
  public function buildForm(array $form, FormStateInterface $form_state, array $submissions = []): array {
    $form['#attributes']['data-hx-boost'] = 'false';
    $form['#attributes']['autocomplete'] = 'off';
    // The card around the form owns the layout.
    $form['actions'] = ['#type' => 'actions', '#theme_wrappers' => []];
    $own = [];
    foreach ($submissions as $submission) {
      if ($submission instanceof Submission && (int) $submission->getOwnerId() === (int) $this->currentUser()->id()) {
        $own[$submission->get('state')->value][] = (int) $submission->id();
      }
    }
    $labels = ['proposed' => $this->t('Discard proposal'), 'draft' => $this->t('Submit week')];
    foreach (array_intersect_key($labels, $own) as $state => $label) {
      sort($own[$state]);
      // The name holds what the reader saw, so an outdated click matches none.
      $name = ($state === 'proposed' ? 'discard_' : 'submit_') . implode('_', $own[$state]);
      $form['actions'][$name] = $this->button($name, (string) $label);
    }
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $name = (string) ($form_state->getTriggeringElement()['#name'] ?? '');
    $input = $form_state->getUserInput();
    // Drupal takes the first button for a posted one that is gone by now.
    if ($name === '' || (!isset($input[$name]) && ($input['_triggering_element_name'] ?? NULL) !== $name)) {
      $this->messenger()->addError($this->t('This week has changed since you opened it. Nothing was submitted or discarded; check the week and try again.'));
      return;
    }
    $ids = explode('_', $name);
    $action = array_shift($ids);
    try {
      $this->mutation->run('owner:' . $this->currentUser()->id(), function () use ($action, $ids): void {
        foreach (Submission::loadMultiple($ids) as $submission) {
          $action === 'discard' ? $this->discard($submission) : $submission->set('state', 'submitted')->save();
        }
      });
      $this->messenger()->addStatus($action === 'discard' ? $this->t('Proposal discarded. No time was recorded.') : $this->t('Week submitted.'));
    }
    catch (\RuntimeException | \DomainException $error) {
      $this->messenger()->addError($error->getMessage());
    }
  }

  /**
   * Discards a proposal, or fails when it was saved in the meantime.
   */
  private function discard(Submission $submission): void {
    $this->proposals->discard($submission);
    if (Submission::load($submission->id())?->get('state')->value !== 'discarded') {
      throw new \DomainException('This proposal was already saved. Nothing was discarded.');
    }
  }

  /**
   * A submit button with its own name.
   *
   * @return array<string, mixed>
   *   The button.
   */
  private function button(string $name, string $label): array {
    return [
      '#type' => 'submit',
      '#name' => $name,
      '#value' => $label,
      '#bb_variant' => 'neutral',
      '#theme_wrappers' => ['input__submit__bb_button'],
    ];
  }

}
