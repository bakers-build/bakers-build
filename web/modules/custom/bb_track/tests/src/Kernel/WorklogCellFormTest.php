<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Url;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Entity\Submission;
use Drupal\bb_track\Entity\Worklog;
use Drupal\bb_track\Form\WorklogCellForm;
use Drupal\island\Render\WrappedRouteRenderer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The dialog that edits all entries of one week cell.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class WorklogCellFormTest extends WorkTimeTestBase {

  use BillingSheetFixtureTrait;

  private const string WEEK = '/week/time?mode=week&date=2026-08-03';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_track_billing_sheet');
    $this->installConfig(['system']);
    $this->container->get('router.builder')->rebuild();
    $this->container->get('theme_installer')->install(['bb_theme']);
    $this->config('system.theme')->set('default', 'bb_theme')->save();
    $this->pushRequest([]);
  }

  /**
   * Only a person with own entries in the cell opens it.
   */
  public function testOnlyTheOwnerOfEntriesOpensTheCell(): void {
    $this->entry(2700);
    self::assertTrue($this->opens($this->employee));
    self::assertFalse($this->opens($this->peer));
    self::assertFalse($this->opens(new AnonymousUserSession()));
    self::assertFalse($this->opens($this->employee, '2026-08-04'));
    self::assertFalse($this->opens($this->employee, '2026-13-40'));
  }

  /**
   * The dialog states the facts and shows one card per entry.
   */
  public function testDialogShowsFactsAndEntries(): void {
    $first = $this->entry(2700);
    $second = $this->entry(900);
    $this->load($second)->setNonBillable(TRUE)->save();
    [$form] = $this->build();
    self::assertSame('Work', (string) $form['#title']);
    self::assertSame('Mon 03 Aug 2026 · 2 entries · 1:00 h', $form[WrappedRouteRenderer::HULL_PROPERTY]['props']['meta']);
    $page = $this->page($form);
    self::assertStringContainsString('No ticket · Customer', $page->text());
    self::assertStringContainsString('Billing account: Project work · Time & Materials', $page->text());
    self::assertSame(['Entry 1', 'Entry 2'], $page->filter('[role=group] > [role=group]')->extract(['aria-label']));
    self::assertSame('0:45', $page->filter('[name="entries[' . $first->id() . '][duration]"]')->attr('value'));
    self::assertCount(0, $page->filter('[name="entries[' . $first->id() . '][non_billable]"][checked]'));
    self::assertCount(1, $page->filter('[name="entries[' . $second->id() . '][non_billable]"][checked]'));
    self::assertSame('Remove entry 2', $page->filter('[name="remove_' . $second->id() . '"]')->attr('aria-label'));
    self::assertStringContainsString('never goes on a billing sheet', $page->text());
  }

  /**
   * Apply stores the posted entries and returns to the week.
   */
  public function testApplyStoresAndReturnsToTheWeek(): void {
    $entry = $this->entry(2700);
    $state = $this->submit([$entry->id() => ['duration' => '1:30', 'description' => 'Refined', 'non_billable' => 1]]);
    self::assertSame([], $state->getErrors());
    $stored = $this->load($entry);
    self::assertSame([5400, 'Refined', TRUE], [
      (int) $stored->get('duration_seconds')->value,
      $stored->get('description')->value,
      $stored->isNonBillable(),
    ]);
    $redirect = $state->disableRedirect(FALSE)->getRedirect();
    self::assertInstanceOf(Url::class, $redirect);
    self::assertSame(self::WEEK, $redirect->toString());
  }

  /**
   * A refused Apply names the field, keeps typed values and stores nothing.
   */
  public function testErrorsStayAtTheirFields(): void {
    $first = $this->entry(2700);
    $second = $this->entry(900);
    $state = $this->submit([
      $first->id() => ['duration' => '1:00', 'description' => 'Fine'],
      $second->id() => ['duration' => '3:75', 'description' => ''],
    ], $form);
    $name = 'entries][' . $second->id() . '][';
    self::assertSame([$name . 'duration', $name . 'description'], array_keys($state->getErrors()));
    self::assertEquals(2700, $this->load($first)->get('duration_seconds')->value);

    $page = $this->page($form);
    $field = $page->filter('[name="entries[' . $second->id() . '][duration]"]');
    self::assertSame(['3:75', 'true', 'autofocus'], [
      $field->attr('value'),
      $field->attr('aria-invalid'),
      $field->attr('autofocus'),
    ]);
    $described = explode(' ', (string) $field->attr('aria-describedby'));
    self::assertStringContainsString('hours:minutes, for example', $page->filter('#' . end($described))->text());
    self::assertSame('1:00', $page->filter('[name="entries[' . $first->id() . '][duration]"]')->attr('value'));
    self::assertCount(1, $page->filter('[autofocus]'));
    // Each message stands at its field only.
    self::assertSame([], $this->container->get('messenger')->messagesByType('error'));
  }

  /**
   * Add entry and Remove change the form only; Apply stores both.
   */
  public function testAddAndRemoveStoreNothingBeforeApply(): void {
    $first = $this->entry(2700);
    $second = $this->entry(900);
    [$form] = $this->post($this->input([$first, $second], ['duration' => '1:00']) + ['add_entry' => 'Add entry']);
    $page = $this->page($form);
    $names = $page->filter('input[name$="[duration]"]')->extract(['name']);
    self::assertCount(3, $names);
    self::assertSame('1:00', $page->filter('[name="entries[' . $first->id() . '][duration]"]')->attr('value'), 'typed values stay');
    self::assertSame($names[2], $page->filter('[autofocus]')->attr('name'));

    [$form] = $this->post($this->input([$first, $second]) + ['remove_' . $second->id() => 'Remove']);
    $page = $this->page($form);
    self::assertCount(1, $page->filter('input[name$="[duration]"]'));
    self::assertSame('1', $page->filter('[name="entries[' . $second->id() . '][removed]"]')->attr('value'));
    self::assertSame([2700, 900], [
      (int) $this->load($first)->get('duration_seconds')->value,
      (int) $this->load($second)->get('duration_seconds')->value,
    ]);
  }

  /**
   * Billed entries are shown disabled with a badge, without Remove.
   */
  public function testBilledEntryIsShownLocked(): void {
    $billed = $this->entry(2700);
    $this->billMonday();
    $open = $this->entry(900);
    [$form] = $this->build();
    $page = $this->page($form);
    foreach (['duration', 'description', 'non_billable'] as $field) {
      self::assertNotNull($page->filter('[name="entries[' . $billed->id() . '][' . $field . ']"]')->attr('disabled'), $field);
      self::assertNull($page->filter('[name="entries[' . $open->id() . '][' . $field . ']"]')->attr('disabled'), $field);
    }
    self::assertStringContainsString('billed · INV-1', $page->text());
    self::assertCount(0, $page->filter('[name="remove_' . $billed->id() . '"]'));
    self::assertCount(1, $page->filter('[name="remove_' . $open->id() . '"]'));
  }

  /**
   * An entry billed or approved while its dialog is open refuses the change.
   */
  public function testChangeOfAnEntryLockedSinceOpeningIsRefused(): void {
    foreach (['billed', 'approved'] as $case) {
      $entry = $this->entry(2700);
      $other = $this->entry(900);
      $typed = $this->input([$entry, $other], ['duration' => '1:30', 'description' => "Refined\r\ntext"]);
      $case === 'billed' ? $this->billMonday() : $this->approve($entry);
      [, $state] = $this->post($typed + ['op' => 'Apply']);
      self::assertSame(['This entry changed. Reload the week.'], array_values(array_map('strval', $state->getErrors())), $case);
      self::assertSame([], $this->container->get('messenger')->messagesByType('status'), $case);
      self::assertSame([2700, 'Work'], [
        (int) $this->load($entry)->get('duration_seconds')->value,
        $this->load($entry)->get('description')->value,
      ], $case);
      $this->container->get('messenger')->deleteAll();
      $this->container->get('database')->update('bb_track_worklog')->fields(['voided' => 1])->execute();
    }
  }

  /**
   * An untouched entry locked since opening does not block the others.
   */
  public function testUntouchedEntryLockedSinceOpeningBlocksNothing(): void {
    $locked = $this->entry(2700);
    $locked->set('description', "First line\nSecond line")->save();
    $locked = $this->load($locked);
    $open = $this->entry(900);
    $typed = $this->input([$open, $locked], ['duration' => '0:30']);
    $typed['entries'][$locked->id()] = ['duration' => '0:45', 'description' => "First line\r\nSecond line"] + $typed['entries'][$locked->id()];
    $this->approve($locked);
    [, $state] = $this->post($typed + ['op' => 'Apply']);
    self::assertSame([], $state->getErrors());
    self::assertEquals(1800, $this->load($open)->get('duration_seconds')->value);
  }

  /**
   * Remove on an entry locked since opening does not act as Apply.
   */
  public function testRemoveOfAnEntryLockedSinceOpeningStoresNothing(): void {
    $open = $this->entry(2700);
    $locked = $this->entry(900);
    $typed = $this->input([$open, $locked], ['duration' => '1:15']);
    $this->approve($locked);
    [$form, $state] = $this->post($typed + ['remove_' . $locked->id() => 'Remove']);
    self::assertSame([], $state->getErrors());
    self::assertSame([], $this->container->get('messenger')->messagesByType('status'));
    self::assertEquals(2700, $this->load($open)->get('duration_seconds')->value);

    [$form, $state] = $this->post($this->sent($form) + ['op' => 'Apply']);
    self::assertSame(['This entry can no longer be changed.'], array_values(array_map('strval', $state->getErrors())));
    self::assertSame('1:15', $this->page($form)->filter('[name="entries[' . $open->id() . '][duration]"]')->attr('value'));
    self::assertEquals(2700, $this->load($open)->get('duration_seconds')->value);
    self::assertEquals(900, $this->load($locked)->get('duration_seconds')->value);
  }

  /**
   * Add entry keeps what was typed into an entry locked since opening.
   */
  public function testAddEntryKeepsTheChangeOfAnEntryLockedSinceOpening(): void {
    $changes = [
      'approved' => ['duration' => '1:30'],
      'draft' => ['duration' => '0:45', 'non_billable' => '1'],
    ];
    foreach ($changes as $case => $change) {
      $entry = $this->entry(2700);
      $typed = $this->input([$entry], $change);
      $case === 'approved' ? $this->approve($entry) : $this->draftMonday();
      [$form] = $this->post($typed + ['add_entry' => 'Add entry']);
      $sent = $this->sent($form);
      foreach (array_keys($sent['entries']) as $key) {
        if (!is_int($key)) {
          $sent['entries'][$key] = ['duration' => '0:30', 'description' => 'Added'] + $sent['entries'][$key];
        }
      }
      self::assertCount(2, $sent['entries'], $case);
      [$form, $state] = $this->post($sent + ['op' => 'Apply']);
      $field = $case === 'approved' ? 'duration' : 'non_billable';
      self::assertSame(['entries][' . $entry->id() . '][' . $field], array_keys($state->getErrors()), $case);
      self::assertSame([], $this->container->get('messenger')->messagesByType('status'), $case);
      $values = $this->sent($form)['entries'][$entry->id()];
      self::assertSame($typed['entries'][$entry->id()][$field], $values[$field] ?? NULL, $case);
      self::assertCount(1, $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->loadByProperties(['voided' => 0]), $case);
      $this->container->get('messenger')->deleteAll();
      $this->container->get('database')->update('bb_track_worklog')->fields(['voided' => 1])->execute();
      $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->resetCache();
    }
  }

  /**
   * Every refused entry shows its own message and keeps its typed values.
   */
  public function testEachEntryLockedSinceOpeningShowsItsError(): void {
    $billed = $this->entry(2700);
    $typed = $this->input([$billed], ['duration' => '1:30', 'description' => 'Refined']);
    $this->billMonday();
    $drafted = $this->entry(900);
    $typed['entries'] += $this->input([$drafted], ['non_billable' => '1'])['entries'];
    $this->draftMonday();
    [$form, $state] = $this->post($typed + ['op' => 'Apply']);
    self::assertSame([
      'entries][' . $billed->id() . '][duration' => 'This entry changed. Reload the week.',
      'entries][' . $drafted->id() . '][non_billable' => 'This entry is on a billing sheet and stays billable.',
    ], array_map('strval', $state->getErrors()));
    $values = $this->sent($form)['entries'];
    self::assertSame(['1:30', 'Refined'], [$values[$billed->id()]['duration'], $values[$billed->id()]['description']]);
    self::assertSame('1', $values[$drafted->id()]['non_billable'] ?? NULL);
  }

  /**
   * Non-billable is refused aloud when a draft sheet took the entry meanwhile.
   */
  public function testNonBillableIsRefusedOnceOnDraftSheet(): void {
    $entry = $this->entry(2700);
    $typed = $this->input([$entry], ['duration' => '0:45', 'non_billable' => '1']);
    $this->draftMonday();
    [, $state] = $this->post($typed + ['op' => 'Apply']);
    self::assertSame(['This entry is on a billing sheet and stays billable.'], array_values(array_map('strval', $state->getErrors())));
    self::assertSame([], $this->container->get('messenger')->messagesByType('status'));
    self::assertFalse($this->load($entry)->isNonBillable());
  }

  /**
   * An entry its owner may no longer update is read-only, not approved.
   */
  public function testEntryWithoutUpdateAccessIsLabelledReadOnly(): void {
    $guest = $this->createUser(['view bb_project', 'view bb_group'], 'guest');
    $this->addMembership($this->fixtureWorkspace(), $guest, ['guest']);
    $this->load($this->worklog('2026-08-03', ['owner' => $guest->id()]));
    $approved = $this->load($this->worklog('2026-08-03', ['owner' => $guest->id()]));
    $this->approve($approved);
    $this->container->get('current_user')->setAccount($guest);
    [$form] = $this->build();
    $text = $this->page($form)->text();
    self::assertSame(1, substr_count($text, 'Read-only'));
    self::assertSame(1, substr_count($text, 'Approved'));
  }

  /**
   * A malformed post is refused like any other wrong input.
   */
  public function testMalformedPostIsRefused(): void {
    $entry = $this->entry(2700);
    $id = $entry->id();
    $nested = array_fill_keys(['duration', 'description', 'version', 'removed'], ['x']);
    foreach (['x', [$id => 'x'], [$id => $nested]] as $entries) {
      [, $state] = $this->post(['entries' => $entries, 'op' => 'Apply']);
      self::assertNotSame([], $state->getErrors());
      self::assertEquals(2700, $this->load($entry)->get('duration_seconds')->value);
    }
  }

  /**
   * A proposed entry stays proposed after Apply.
   */
  public function testApplyBooksNoProposedEntry(): void {
    $proposal = Submission::create(['state' => 'proposed']);
    $proposal->save();
    $entry = $this->container->get('bb_track.activity_input')->input(['submission_id' => (int) $proposal->id()] + $this->activity('p1'));
    $this->submit([$entry->id() => ['duration' => '0:30', 'description' => 'Shorter']]);
    $stored = $this->load($entry);
    self::assertSame(['proposed', 1800], [$stored->get('state')->value, (int) $stored->get('duration_seconds')->value]);
  }

  /**
   * In the dialog the form posts itself and Cancel closes to the week.
   */
  public function testDialogRequestAttachesHtmx(): void {
    $this->entry(2700);
    $this->pushRequest(['_wrapper_format' => 'island_dialog']);
    [$form] = $this->build();
    self::assertStringContainsString('_wrapper_format=island_dialog', (string) $form['#attributes']['data-hx-post']);
    $row = $form[WrappedRouteRenderer::ACTIONS_SLOT_PROPERTY];
    self::assertSame(['cancel', 'submit'], Element::children($row, TRUE));
    self::assertSame(self::WEEK, $row['cancel']['#props']['href']);
    self::assertSame('Apply', (string) $row['submit']['#value']);
  }

  /**
   * Whether the account may open the project's cell on the day.
   */
  private function opens(AccountInterface $account, string $date = '2026-08-03'): bool {
    $this->container->get('current_user')->setAccount($account);
    return $this->container->get('access_manager')->checkNamedRoute('bb_track.week.cell', $this->cell($date), $account);
  }

  /**
   * The route's arguments.
   *
   * @return array{date: string, project: string, ticket: string}
   *   Arguments.
   */
  private function cell(string $date = '2026-08-03'): array {
    return ['date' => $date, 'project' => (string) $this->project->id(), 'ticket' => '0'];
  }

  /**
   * Builds the form of the Monday cell.
   *
   * @return array{0: array<string, mixed>, 1: \Drupal\Core\Form\FormStateInterface}
   *   Form and state.
   */
  private function build(): array {
    $state = new FormState();
    $state->addBuildInfo('args', array_values($this->cell()));
    return [$this->container->get('form_builder')->buildForm(WorklogCellForm::class, $state), $state];
  }

  /**
   * Posts raw input the way the browser does.
   *
   * @param array<string, mixed> $input
   *   Raw input.
   *
   * @return array{0: array<string, mixed>, 1: \Drupal\Core\Form\FormStateInterface}
   *   Form and state.
   */
  private function post(array $input): array {
    $state = new FormState();
    // Form API remembers errors per request, not per form state.
    $state->clearErrors();
    $state->addBuildInfo('args', array_values($this->cell()));
    $this->pushRequest([], 'POST');
    $state->setUserInput($input + [
      'form_id' => 'bb_track_week_cell_form',
      'form_token' => $this->container->get('csrf_token')->get('form_token_placeholder_' . Crypt::hashBase64('bb_track_week_cell_form')),
    ]);
    $state->disableRedirect();
    return [$this->container->get('form_builder')->buildForm(WorklogCellForm::class, $state), $state];
  }

  /**
   * Presses Apply with these values over the stored ones.
   *
   * @param array<int|string, array<string, mixed>> $values
   *   Posted values by entry.
   * @param array<string, mixed>|null $form
   *   Receives the answered form.
   *
   * @param-out array<string, mixed> $form
   */
  private function submit(array $values, ?array &$form = NULL): FormStateInterface {
    $input = ['entries' => [], 'op' => 'Apply'];
    foreach ($values as $id => $entry) {
      $stored = Worklog::load($id);
      assert($stored instanceof Worklog);
      $input['entries'][$id] = $entry + ['version' => $this->load($stored)->version(), 'removed' => '0'];
    }
    [$form, $state] = $this->post($input);
    return $state;
  }

  /**
   * The input of a dialog that shows these entries.
   *
   * @param list<\Drupal\bb_track\Entity\Worklog> $entries
   *   Entries.
   * @param array<string, string> $typed
   *   Values typed into the first entry.
   *
   * @return array{entries: array<int|string, array<string, string>>}
   *   Raw input.
   */
  private function input(array $entries, array $typed = []): array {
    $input = [];
    foreach ($entries as $delta => $entry) {
      $input[$entry->id()] = ($delta === 0 ? $typed : []) + [
        'version' => $entry->version(),
        'duration' => '0:15',
        'description' => 'Work',
        'removed' => '0',
      ];
    }
    return ['entries' => $input];
  }

  /**
   * The rendered form.
   *
   * @param array<string, mixed> $form
   *   The form.
   */
  private function page(array $form): Crawler {
    return new Crawler((string) $this->container->get('renderer')->renderInIsolation($form));
  }

  /**
   * The entries the browser sends from the answered form.
   *
   * @param array<string, mixed> $form
   *   The form.
   *
   * @return array{entries: array<int|string, array<string, string>>}
   *   Raw input, without disabled controls.
   */
  private function sent(array $form): array {
    $page = new Crawler((string) $this->container->get('renderer')->renderInIsolation($form), 'http://localhost/');
    return ['entries' => $page->filter('form')->form()->getPhpValues()['entries']];
  }

  /**
   * Makes the cell's address the current request.
   *
   * @param array<string, string> $query
   *   Further query.
   * @param string $method
   *   The HTTP method.
   */
  private function pushRequest(array $query, string $method = 'GET'): void {
    $request = Request::create('/time/week/cell/2026-08-03/' . $this->project->id() . '/0?' . http_build_query(['destination' => self::WEEK] + $query), $method);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
  }

  /**
   * Puts all open time of Monday on a draft sheet.
   */
  private function draftMonday(): BillingSheet {
    return $this->sheets()->create($this->account(), '2026-08-03', '2026-08-03', NULL, NULL);
  }

  /**
   * Bills all open time of Monday.
   */
  private function billMonday(): void {
    $this->sheets()->bill($this->draftMonday(), 'INV-1');
  }

  /**
   * Approves the entry in storage.
   */
  private function approve(Worklog $entry): void {
    $this->container->get('database')->update('bb_track_worklog')->fields(['state' => 'approved'])->condition('id', $entry->id())->execute();
    $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->resetCache([$entry->id()]);
  }

  /**
   * A stored recorded entry of the employee on Monday.
   */
  private function entry(int $seconds): Worklog {
    return $this->load($this->worklog('2026-08-03', ['seconds' => $seconds, 'owner' => $this->employee->id()]));
  }

  /**
   * The stored entry.
   */
  private function load(Worklog $entry): Worklog {
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->loadUnchanged($entry->id());
    assert($stored instanceof Worklog);
    return $stored;
  }

}
