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
 * Discard and Submit act only on the employee's own submissions.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class SubmissionActionFormTest extends WorkTimeTestBase {

  /**
   * A proposal offers Discard, a draft offers Submit, and both act.
   */
  public function testSubmitOnlyForDraftAndDiscardOnlyForProposal(): void {
    $proposal = Submission::create(['state' => 'proposed']);
    $proposal->save();
    $draft = Submission::create();
    $draft->save();
    $form = $this->container->get('form_builder')->getForm(SubmissionActionForm::class, [$proposal, $draft]);
    self::assertArrayHasKey('discard_' . $proposal->id(), $form['actions']);
    self::assertArrayNotHasKey('submit_' . $proposal->id(), $form['actions']);
    self::assertArrayHasKey('submit_' . $draft->id(), $form['actions']);
    self::assertArrayNotHasKey('discard_' . $draft->id(), $form['actions']);
    self::assertSame('Submit week', (string) $form['actions']['submit_' . $draft->id()]['#value']);
    $this->press([$proposal, $draft], 'discard_' . $proposal->id());
    self::assertSame('discarded', Submission::load($proposal->id())->get('state')->value);
    $this->press([$draft], 'submit_' . $draft->id());
    self::assertSame('submitted', Submission::load($draft->id())->get('state')->value);
  }

  /**
   * A peer handed someone else's proposal gets no action and changes nothing.
   */
  public function testPeerCannotDiscardForeignProposal(): void {
    $proposal = Submission::create(['state' => 'proposed']);
    $proposal->save();
    $this->container->get('current_user')->setAccount($this->peer);
    $form = $this->container->get('form_builder')->getForm(SubmissionActionForm::class, [$proposal]);
    self::assertArrayNotHasKey('discard_' . $proposal->id(), $form['actions'] ?? []);
    $this->press([$proposal], 'discard_' . $proposal->id());
    self::assertSame('proposed', Submission::load($proposal->id())->get('state')->value);
  }

  /**
   * A proposal saved in the meantime is not reported as discarded.
   */
  public function testStaleDiscardIsNotReportedAsSuccess(): void {
    $proposal = Submission::create(['state' => 'proposed']);
    $proposal->save();
    $stored = Submission::load($proposal->id());
    $stored->serviceTransition = TRUE;
    $stored->set('state', 'draft')->save();
    $this->press([$proposal], 'discard_' . $proposal->id());
    $messages = $this->container->get('messenger')->all();
    self::assertArrayNotHasKey('status', $messages);
    self::assertNotEmpty($messages['error'] ?? []);
    self::assertSame('draft', Submission::load($proposal->id())->get('state')->value);
  }

  /**
   * A click on an outdated card never runs the action the card has by now.
   */
  public function testClickOnAnOutdatedCardChangesNothing(): void {
    $draft = Submission::create();
    $draft->save();
    $proposal = Submission::create(['state' => 'proposed']);
    $proposal->save();
    // The page offered "Submit week"; the week holds a new proposal by now.
    $this->click([$proposal], 'submit_' . $draft->id());
    self::assertSame('proposed', Submission::load($proposal->id())->get('state')->value);
    self::assertSame('draft', Submission::load($draft->id())->get('state')->value);
    self::assertCount(1, $this->container->get('messenger')->deleteAll()['error'] ?? []);
    // The page offered "Discard proposal"; the week was saved by now.
    $this->click([$draft], 'discard_' . $draft->id());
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
    $proposal = Submission::create(['state' => 'proposed']);
    $proposal->save();
    $form = $this->container->get('form_builder')->getForm(SubmissionActionForm::class, [$proposal]);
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
