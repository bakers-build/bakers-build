<?php

declare(strict_types=1);

namespace Drupal\bb_track\Form;

use Drupal\Component\Utility\Html;
use Drupal\Component\Uuid\Uuid;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\Template\Attribute;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Entity\Worklog;
use Drupal\bb_track\WeekCellEditor;
use Drupal\bb_track\WeekRowLabels;
use Drupal\bb_track\WeekSheetCell;
use Drupal\bb_track\WorkTimeRules;
use Drupal\island\Form\WrappedDialogFormTrait;
use Drupal\island\Render\WrappedRouteRenderer;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Edits all entries of one week cell in the dialog.
 *
 * Add entry and Remove only rebuild the form from its posted input; Apply
 * stores everything together.
 *
 * @phpstan-import-type PostedEntry from \Drupal\bb_track\WeekCellEditor
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final class WorklogCellForm extends FormBase implements TrustedCallbackInterface {

  use WrappedDialogFormTrait;

  /**
   * Reads and stores the cell.
   */
  protected WeekCellEditor $editor;

  /**
   * Names the project and ticket.
   */
  protected WeekRowLabels $labels;

  /**
   * Identifies added entries, so a repeated post adds nothing.
   */
  protected UuidInterface $uuid;

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = new static();
    $form->islandResponder = $container->get('island.responder');
    $form->editor = $container->get('bb_track.week_cell_editor');
    $form->labels = $container->get('bb_track.week_row_labels');
    $form->uuid = $container->get('uuid');
    $form->entityTypeManager = $container->get('entity_type.manager');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['renderCards'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_track_week_cell_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, string $date = '', string $project = '', string $ticket = ''): array {
    $cell = new WeekSheetCell($date, (int) $project, (int) $ticket ?: NULL, '', NULL, NULL);
    $form_state->set('cell', $cell);
    $stored = [];
    foreach ($this->editor->entries($cell) as $entry) {
      $stored[(int) $entry->id()] = $entry;
    }
    $form['#attributes']['data-hx-boost'] = 'false';
    $form['#attributes']['autocomplete'] = 'off';
    $form['#cache']['max-age'] = 0;
    $form['#pre_render'][] = [FieldErrors::class, 'keepAtFields'];
    $form['messages'] = ['#type' => 'status_messages', '#weight' => -1000];
    // Enter presses the first submit button of a form: that must be Apply,
    // not Remove.
    $form['enter'] = [
      '#type' => 'submit',
      '#value' => $this->t('Apply'),
      '#name' => 'enter',
      '#attributes' => ['hidden' => 'hidden', 'tabindex' => '-1'],
    ];
    $facts = $this->facts($cell, $stored);
    $form['#title'] = $facts['#title'];
    $form[WrappedRouteRenderer::HULL_PROPERTY] = [
      'prepare' => [FieldErrors::class, 'keepAtFields'],
      'props' => ['meta' => $this->meta($date, $stored)],
    ];
    $form['cards'] = [
      '#pre_render' => [[self::class, 'renderCards']],
      '#label' => (string) $this->t('Entries, @date', ['@date' => (new \DateTimeImmutable($date))->format('D d M Y')]),
      'facts' => $facts['facts'],
      'entries' => ['#tree' => TRUE] + $this->entryElements($form_state, $stored),
      'add' => [
        '#type' => 'submit',
        '#value' => $this->t('Add entry'),
        '#name' => 'add_entry',
        '#submit' => ['::addEntry'],
        '#limit_validation_errors' => [],
        '#theme_wrappers' => ['input__submit__bb_button'],
        '#bb_variant' => 'neutral',
        '#bb_icon' => 'plus',
        '#attributes' => ['formnovalidate' => 'formnovalidate'] + ($form_state->get('focus') === 'add' ? ['autofocus' => 'autofocus'] : []),
      ],
      'note' => $this->note($this->t('Non-billable time counts as your time and against the budget, but never goes on a billing sheet.')),
    ];
    $form_state->set('focus', NULL);
    $form['actions'] = [
      '#type' => 'actions',
      'cancel' => [
        '#type' => 'component',
        '#component' => 'bb_theme:button',
        '#props' => [
          'variant' => 'neutral',
          'label' => (string) $this->t('Cancel'),
          'href' => $this->returnUrl()->toString(),
          'attributes' => new Attribute(['data-dialog-cancel' => 'data-dialog-cancel']),
        ],
        '#weight' => -10,
      ],
      'submit' => [
        '#type' => 'submit',
        '#value' => $this->t('Apply'),
        '#theme_wrappers' => ['input__submit__bb_button'],
      ],
    ];
    $this->attachDialogHtmx($form);
    return $form;
  }

  /**
   * The title, and the lines naming ticket, customer and billing account.
   *
   * @param \Drupal\bb_track\WeekSheetCell $cell
   *   The cell.
   * @param array<int, \Drupal\bb_track\Entity\Worklog> $stored
   *   The cell's entries.
   *
   * @return array<string, mixed>
   *   Form elements.
   */
  private function facts(WeekSheetCell $cell, array $stored): array {
    $lines = $this->labels->cell($cell->projectId . ':' . ($cell->ticketId ?? 0))['lines'];
    $accounts = [];
    foreach ($stored as $entry) {
      $account = $entry->get('account_id')->entity;
      if ($account instanceof Account) {
        $accounts[(int) $account->id()] = self::accountLabel($account);
      }
    }
    $texts = array_filter([
      implode(' ', array_column($lines[1] ?? [], 'value')),
      // Plain text: the component escapes it, so undo the placeholder's.
      $accounts === [] ? '' : Html::decodeEntities((string) $this->formatPlural(count($accounts), 'Billing account: @names', 'Billing accounts: @names', ['@names' => implode(', ', $accounts)])),
    ]);
    return [
      '#title' => $lines[0][0]['value'],
      'facts' => [
        '#type' => 'component',
        '#component' => 'bb_theme:zone',
        '#props' => ['inset' => 'none', 'gap' => 'none'],
        '#slots' => ['content' => array_map($this->note(...), array_values($texts))],
      ],
    ];
  }

  /**
   * An account as "Name · Type", with its monthly budget.
   */
  private static function accountLabel(Account $account): string {
    $types = $account->getFieldDefinition('billing_type')->getSetting('allowed_values');
    return implode(' · ', array_filter([
      (string) $account->label(),
      (string) ($types[$account->get('billing_type')->value] ?? ''),
      $account->get('budget_resets_monthly')->value ? (string) t('Monthly') : '',
    ]));
  }

  /**
   * The stored day, count and sum, e.g. "Mon 14 Dec 2026 · 2 entries · 1:00 h".
   *
   * @param string $date
   *   Y-m-d.
   * @param array<int, \Drupal\bb_track\Entity\Worklog> $stored
   *   The cell's entries.
   */
  private function meta(string $date, array $stored): string {
    $seconds = array_sum(array_map(static fn (Worklog $entry): int => (int) $entry->get('duration_seconds')->value, $stored));
    return implode(' · ', [
      (new \DateTimeImmutable($date))->format('D d M Y'),
      (string) $this->formatPlural(count($stored), '1 entry', '@count entries'),
      (string) $this->t('@duration h', ['@duration' => WorklogFormLayout::formatDuration($seconds)]),
    ]);
  }

  /**
   * A quiet line of text.
   *
   * @return array<string, mixed>
   *   A component render array.
   */
  private function note(string|\Stringable $text): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:text',
      '#props' => ['text' => (string) $text, 'size' => 'meta', 'tone' => 'light'],
    ];
  }

  /**
   * One element group per entry: the posted ones, at first the stored ones.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Form state.
   * @param array<int, \Drupal\bb_track\Entity\Worklog> $stored
   *   The cell's entries.
   *
   * @return array<int|string, array<string, mixed>>
   *   Elements by worklog id or new UUID.
   */
  private function entryElements(FormStateInterface $form_state, array $stored): array {
    $raw = $form_state->getUserInput();
    $input = $raw['entries'] ?? NULL;
    if ($input !== NULL) {
      // Drop what no browser posts: Form API fails on it.
      $input = array_filter((array) $input, static fn (mixed $entry): bool => is_array($entry) && !is_array($entry['version'] ?? ''));
      $form_state->setUserInput(['entries' => $input] + $raw);
    }
    $elements = [];
    $number = 0;
    foreach ($input ?? $stored as $key => $posted) {
      if (!is_int($key) && !Uuid::isValid($key)) {
        continue;
      }
      $entry = $stored[$key] ?? NULL;
      $removed = is_array($posted) && !empty($posted['removed']);
      $elements[$key] = [
        'version' => ['#type' => 'hidden', '#default_value' => $entry?->version() ?? ''],
        'removed' => ['#type' => 'hidden', '#default_value' => '0'],
      ];
      if (!$removed) {
        $elements[$key] += $this->card($key, ++$number, $entry, $form_state->get('focus') === $key);
      }
    }
    return $elements;
  }

  /**
   * The visible controls of one entry.
   *
   * @return array<string, mixed>
   *   Elements duration, description, non_billable and remove or badge.
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  private function card(int|string $key, int $number, ?Worklog $entry, bool $focus): array {
    $locked = $entry !== NULL && WeekCellEditor::isLocked($entry);
    $card = [
      '#label' => (string) $this->t('Entry @number', ['@number' => $number]),
      'duration' => [
        '#type' => 'bb_time',
        '#minimum' => 60,
        '#maximum' => WorkTimeRules::MAX_ENTRY_SECONDS,
        '#format_error' => WorkTimeRules::durationError('abc'),
        '#range_error' => WorkTimeRules::durationError('0'),
        '#title' => ProposedEntryLayout::durationTitle(),
        '#required' => TRUE,
        '#required_error' => WorkTimeRules::durationError(''),
        '#default_value' => $entry === NULL ? '' : WorklogFormLayout::formatDuration((int) $entry->get('duration_seconds')->value),
        '#disabled' => $locked,
        '#bb_inline_error' => TRUE,
        '#attributes' => ['autocomplete' => 'off'] + ($focus ? ['autofocus' => 'autofocus'] : []),
      ],
      'description' => [
        '#type' => 'textarea',
        '#title' => $this->t('Description'),
        '#rows' => 2,
        '#maxlength' => 2000,
        '#required' => TRUE,
        '#required_error' => WorkTimeRules::descriptionError(''),
        '#default_value' => $entry?->get('description')->value ?? '',
        '#disabled' => $locked,
        '#bb_inline_error' => TRUE,
      ],
      'non_billable' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Non-billable'),
        '#default_value' => (bool) $entry?->isNonBillable(),
        // An entry on a draft sheet stays billable.
        '#disabled' => $locked || ($entry !== NULL && !$entry->get('billing_sheet_id')->isEmpty()),
        '#bb_inline_error' => TRUE,
      ],
    ];
    if ($locked) {
      $card['badge'] = [
        '#type' => 'component',
        '#component' => 'bb_theme:badge',
        '#props' => [
          'label' => $entry->billedLabel() ?? (string) ($entry->get('state')->value === 'approved' ? $this->t('Approved') : $this->t('Read-only')),
          'tone' => 'neutral',
        ],
      ];
      return $card;
    }
    $card['remove'] = [
      '#type' => 'submit',
      '#value' => $this->t('Remove'),
      '#name' => 'remove_' . $key,
      '#entry_key' => $key,
      '#submit' => ['::removeEntry'],
      '#limit_validation_errors' => [],
      '#theme_wrappers' => ['input__submit__bb_button'],
      '#bb_variant' => 'danger',
      '#attributes' => [
        'aria-label' => (string) $this->t('Remove entry @number', ['@number' => $number]),
        'formnovalidate' => 'formnovalidate',
      ],
    ];
    return $card;
  }

  /**
   * Hands the processed controls to the card components.
   *
   * @param array<string, mixed> $element
   *   The `cards` element.
   *
   * @return array<string, mixed>
   *   The element with facts, cards and note in one component.
   */
  public static function renderCards(array $element): array {
    $cards = [];
    foreach (Element::children($element['entries']) as $key) {
      $entry = &$element['entries'][$key];
      if (!isset($entry['duration'])) {
        continue;
      }
      $cards[] = [
        '#type' => 'component',
        '#component' => 'bb_theme:form_entry',
        '#props' => ['label' => $entry['#label'], 'layout' => 'card'],
        '#slots' => [
          'narrow' => $entry['duration'],
          'wide' => $entry['description'],
          'option' => $entry['non_billable'],
          'remove' => $entry['remove'] ?? $entry['badge'],
        ],
      ];
      // The hidden fields stay where they are.
      unset($entry['duration'], $entry['description'], $entry['non_billable'], $entry['remove'], $entry['badge']);
    }
    unset($entry);
    $rows = [
      '#type' => 'component',
      '#component' => 'bb_theme:form_rows',
      '#props' => ['label' => $element['#label'], 'layout' => 'cards'],
      '#slots' => ['entries' => $cards, 'add' => $element['add']],
    ];
    $element['content'] = [
      '#type' => 'component',
      '#component' => 'bb_theme:zone',
      '#props' => ['inset' => 'none', 'gap' => 'md'],
      '#slots' => ['content' => [$element['facts'], $rows, $element['note']]],
    ];
    unset($element['facts'], $element['add'], $element['note']);
    return $element;
  }

  /**
   * Adds an empty entry to the form.
   *
   * @SuppressWarnings("PHPMD.UnusedFormalParameter")
   */
  public function addEntry(array &$form, FormStateInterface $form_state): void {
    $input = $form_state->getUserInput();
    $key = $this->uuid->generate();
    $input['entries'][$key] = ['version' => '', 'removed' => '0', 'duration' => '', 'description' => ''];
    $form_state->setUserInput($input)->set('focus', $key)->setRebuild();
  }

  /**
   * Takes an entry out of the form; Apply removes a stored one.
   *
   * @SuppressWarnings("PHPMD.UnusedFormalParameter")
   */
  public function removeEntry(array &$form, FormStateInterface $form_state): void {
    $input = $form_state->getUserInput();
    $key = $form_state->getTriggeringElement()['#entry_key'];
    $input['entries'][$key]['removed'] = '1';
    if (!is_int($key)) {
      unset($input['entries'][$key]);
    }
    $form_state->setUserInput($input)->set('focus', 'add')->setRebuild();
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $this->setErrors($form, $form_state, $this->editor->check($form_state->get('cell'), $this->posted($form_state)));
    foreach (Element::children($form['cards']['entries']) as $key) {
      foreach (['duration', 'description', 'non_billable'] as $field) {
        if (isset($form_state->getErrors()["entries][$key][$field"])) {
          $form['cards']['entries'][$key][$field]['#attributes']['autofocus'] = 'autofocus';
          return;
        }
      }
    }
  }

  /**
   * Puts the editor's messages at their fields.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Form state.
   * @param array<int|string, array<string, string>> $errors
   *   Messages by entry and field.
   */
  private function setErrors(array $form, FormStateInterface $form_state, array $errors): void {
    foreach ($errors as $key => $messages) {
      foreach ($messages as $field => $message) {
        // A message about the whole entry stands at its first field. A
        // disabled or removed entry has none to correct.
        $field = $field === '' ? 'duration' : $field;
        $element = $form['cards']['entries'][$key][$field] ?? NULL;
        $name = $element === NULL || !empty($element['#disabled']) ? '' : "entries][$key][$field";
        $form_state->setErrorByName($name, $message);
      }
    }
  }

  /**
   * The posted entries, as the editor takes them.
   *
   * Form API gives a disabled control its stored value. When the entry was
   * locked only after the dialog opened, the browser still posted what was
   * typed: the editor gets that, so it refuses the change instead of losing it.
   *
   * @return array<int|string, PostedEntry>
   *   Entries by worklog id or new UUID.
   */
  private function posted(FormStateInterface $form_state): array {
    $entries = array_filter((array) $form_state->getValue('entries'), is_array(...));
    foreach ($entries as $key => $values) {
      $typed = $form_state->getUserInput()['entries'][$key] ?? [];
      // Without a posted duration the entry was locked from the start.
      if (is_string($typed['duration'] ?? NULL) && is_string($typed['description'] ?? NULL)) {
        $entries[$key] = [
          'duration' => $typed['duration'],
          'description' => $typed['description'],
          'non_billable' => $typed['non_billable'] ?? NULL,
        ] + $values;
      }
    }
    return array_map(static fn (array $values): array => [
      'version' => (string) ($values['version'] ?? ''),
      'duration' => (string) ($values['duration'] ?? ''),
      'description' => (string) ($values['description'] ?? ''),
      'non_billable' => !empty($values['non_billable']),
      'removed' => !empty($values['removed']),
    ], $entries);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    try {
      $errors = $this->editor->apply($form_state->get('cell'), $this->posted($form_state), $this->submissionId());
    }
    catch (\Throwable $error) {
      $this->logger('bb_track')->error('Saving the entries of a week cell failed: @message', ['@message' => $error->getMessage()]);
      $errors = [['' => (string) $this->t('The entries could not be saved. Nothing was changed.')]];
    }
    if ($errors !== []) {
      // Changed since validation: the form stays open with what was typed.
      foreach (array_unique(array_merge(...array_map(array_values(...), array_values($errors)))) as $message) {
        $this->messenger()->addError($message);
      }
      $form_state->setRebuild();
      return;
    }
    $this->messenger()->addStatus($this->t('Entries saved. Proposed entries stay proposed until you save the week.'));
    $this->respondAtReturnUrl($form_state);
  }

  /**
   * The submission the week reviews, from the address.
   */
  private function submissionId(): ?int {
    $uuid = $this->getRequest()->query->get('submission');
    $found = is_string($uuid) && Uuid::isValid($uuid)
      ? $this->entityTypeManager->getStorage('bb_track_submission')->loadByProperties(['uuid' => $uuid])
      : [];
    return $found === [] ? NULL : (int) reset($found)->id();
  }

}
