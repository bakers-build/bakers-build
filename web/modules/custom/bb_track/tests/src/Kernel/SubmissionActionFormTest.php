<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Form\EnforcedResponseException;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element;
use Drupal\bb_track\Entity\Submission;
use Drupal\bb_track\Form\SubmissionActionForm;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Discard proposal and Submit week act only on the employee's own submissions.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class SubmissionActionFormTest extends WorkTimeTestBase {

  /**
   * A draft offers Submit; a proposal and a foreign draft offer nothing.
   */
  public function testSubmitOnlyForOwnDrafts(): void {
    $proposal = Submission::create(['state' => 'proposed']);
    $proposal->save();
    $draft = Submission::create();
    $draft->save();
    $form = $this->container->get('form_builder')->getForm(SubmissionActionForm::class, [$proposal, $draft]);
    self::assertSame(['submit_' . $draft->id()], Element::children($form['actions']));
    self::assertSame('Submit week', (string) $form['actions']['submit_' . $draft->id()]['#value']);
    $this->press([$draft], 'submit_' . $draft->id());
    self::assertSame('submitted', Submission::load($draft->id())->get('state')->value);
    $this->container->get('current_user')->setAccount($this->peer);
    $form = $this->container->get('form_builder')->getForm(SubmissionActionForm::class, [$draft]);
    self::assertSame([], Element::children($form['actions']));
  }

  /**
   * A click on an outdated card never runs the action the card has by now.
   */
  public function testClickOnAnOutdatedCardChangesNothing(): void {
    $draft = Submission::create();
    $draft->save();
    $other = Submission::create();
    $other->save();
    // The page offered to submit one draft; the week holds another by now.
    $this->click([$other], 'submit_' . $draft->id());
    self::assertSame('draft', Submission::load($other->id())->get('state')->value);
    self::assertSame('draft', Submission::load($draft->id())->get('state')->value);
    self::assertSame(['error'], array_keys($this->container->get('messenger')->deleteAll()));
    // The same request with the offered button does act.
    $this->click([$draft], 'submit_' . $draft->id());
    self::assertSame('submitted', Submission::load($draft->id())->get('state')->value);
    self::assertSame(['status'], array_keys($this->container->get('messenger')->deleteAll()));
  }

  /**
   * Several drafts in one week share one button that submits all of them.
   */
  public function testOneButtonSubmitsEveryDraftOfTheWeek(): void {
    $drafts = [Submission::create(), Submission::create()];
    foreach ($drafts as $draft) {
      $draft->save();
    }
    $form = $this->container->get('form_builder')->getForm(SubmissionActionForm::class, array_reverse($drafts));
    $button = 'submit_' . $drafts[0]->id() . '_' . $drafts[1]->id();
    self::assertSame([$button], Element::children($form['actions']));
    $this->click($drafts, $button);
    foreach ($drafts as $draft) {
      self::assertSame('submitted', Submission::load($draft->id())->get('state')->value);
    }
    self::assertCount(1, $this->container->get('messenger')->all()['status'] ?? []);
  }

  /**
   * The action form turns browser autocomplete off.
   */
  public function testActionFormTurnsAutocompleteOff(): void {
    $draft = Submission::create();
    $draft->save();
    $form = $this->container->get('form_builder')->getForm(SubmissionActionForm::class, [$draft]);
    self::assertSame('off', $form['#attributes']['autocomplete'] ?? NULL);
  }

  /**
   * Posts the action form as a browser does.
   *
   * A programmed submit skips Drupal's fallback to the first button.
   *
   * @param list<\Drupal\bb_track\Entity\Submission> $submissions
   *   What the week holds when the post arrives.
   * @param string $button
   *   The name of the clicked button.
   */
  private function click(array $submissions, string $button): void {
    $state = (new FormState())->setUserInput([
      'form_id' => 'bb_track_submission_actions',
      'form_token' => $this->container->get('csrf_token')->get('form_token_placeholder_' . Crypt::hashBase64('bb_track_submission_actions')),
      $button => 'Clicked',
    ]);
    $state->addBuildInfo('args', [$submissions]);
    try {
      $this->container->get('form_builder')->buildForm(SubmissionActionForm::class, $state);
    }
    catch (EnforcedResponseException) {
      // The redirect after a submit.
    }
    self::assertTrue($state->isExecuted());
  }

  /**
   * Submits the action form with one button.
   *
   * @param list<\Drupal\bb_track\Entity\Submission> $submissions
   *   Build argument.
   * @param string $button
   *   The triggering button name.
   */
  private function press(array $submissions, string $button): FormStateInterface {
    $state = new FormState();
    $state->setValues(['_triggering_element_name' => $button]);
    $this->container->get('form_builder')->submitForm(SubmissionActionForm::class, $state, $submissions);
    return $state;
  }

}
