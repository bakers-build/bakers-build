<?php

declare(strict_types=1);

namespace Drupal\bb_track\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\bb_track\Entity\Submission;
use Drupal\bb_track\WorkTimeMutation;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Submit week for the viewer's own drafts.
 */
final class SubmissionActionForm extends FormBase {

  /**
   * Runs an action on all its submissions or on none.
   */
  protected WorkTimeMutation $mutation;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = new static();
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
      if ($submission instanceof Submission && $submission->get('state')->value === 'draft'
        && (int) $submission->getOwnerId() === (int) $this->currentUser()->id()) {
        $own[] = (int) $submission->id();
      }
    }
    if ($own !== []) {
      sort($own);
      // The name holds what the reader saw, so an outdated click matches none.
      $name = 'submit_' . implode('_', $own);
      $form['actions'][$name] = [
        '#type' => 'submit',
        '#name' => $name,
        '#value' => $this->t('Submit week'),
        '#bb_variant' => 'neutral',
        '#theme_wrappers' => ['input__submit__bb_button'],
      ];
    }
    elseif (($form_state->getUserInput()['form_id'] ?? NULL) === $this->getFormId()) {
      // Drupal never submits a form without buttons: answer the click here.
      $this->refuseOutdated();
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
      $this->refuseOutdated();
      return;
    }
    $ids = array_slice(explode('_', $name), 1);
    try {
      $this->mutation->run('owner:' . $this->currentUser()->id(), function () use ($ids): void {
        foreach (Submission::loadMultiple($ids) as $submission) {
          $submission->set('state', 'submitted')->save();
        }
      });
      $this->messenger()->addStatus($this->t('Week submitted.'));
    }
    catch (\RuntimeException | \DomainException $error) {
      $this->messenger()->addError($error->getMessage());
    }
  }

  /**
   * Says that the week no longer offers what was clicked.
   */
  private function refuseOutdated(): void {
    $this->messenger()->addError($this->t('This week has changed since you opened it. Nothing was submitted; check the week and try again.'));
  }

}
