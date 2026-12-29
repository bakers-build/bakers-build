<?php

declare(strict_types=1);

namespace Drupal\bb_track\Form;

use Drupal\Component\Render\PlainTextOutput;
use Drupal\Component\Utility\Html;
use Drupal\Component\Uuid\Uuid;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Htmx\Htmx;
use Drupal\Core\Render\Element;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Template\Attribute;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbMilestone;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_track\AccountEditor;
use Drupal\bb_track\AccountFees;
use Drupal\bb_track\AccountValidation;
use Drupal\bb_track\Entity\Account;
use Drupal\island\Form\WrappedDialogFormBase;
use Drupal\island\Render\WrappedRouteRenderer;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The New / Edit billing account dialog: name, terms, external ID and active.
 *
 * Opened over the Billing tab or the account's page, a dialog with JavaScript,
 * a plain page without. No ticket field (tickets link on the ticket) and
 * no default switch (Make default is on the account's page). Only the fields
 * of the chosen type and kind render; htmx re-renders them when either changes.
 * Without JavaScript, Save shows the fields of a changed type first and
 * stores nothing. Add milestone and Remove only rebuild the form from its
 * posted input; Save stores everything together.
 *
 * @phpstan-import-type PostedRow from \Drupal\bb_track\AccountEditor
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
final class AccountEditForm extends WrappedDialogFormBase implements TrustedCallbackInterface {

  /**
   * The ids of the wrappers htmx swaps when the type or the kind changes.
   *
   * The type stands outside both and the kind outside the terms, so the control
   * just used keeps the focus.
   */
  private const string TERMS_ID = 'bakers-track-account-terms';
  private const string KIND_ID = 'bakers-track-account-kind';

  /**
   * Checks and stores the account.
   */
  protected AccountEditor $editor;

  /**
   * Reads the milestone fees.
   */
  protected AccountFees $fees;

  /**
   * Identifies added rows, so a repeated post adds nothing.
   */
  protected UuidInterface $uuid;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->editor = $container->get('bb_track.account_editor');
    $form->fees = $container->get('bb_track.account_fees');
    $form->uuid = $container->get('uuid');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['renderFields'];
  }

  /**
   * The trigger opening this dialog for a new or an existing account.
   *
   * It returns to $page, by default the project's list of accounts.
   *
   * @return array<string, mixed>
   *   A button component.
   */
  public static function trigger(BbProjectInterface $project, ?Account $billing_account, string $label, string $variant, bool $icon_only, ?Url $page = NULL): array {
    $parameters = ['bb_project' => $project->uuid()];
    $route = 'bb_track.account_add';
    if ($billing_account instanceof Account) {
      $route = 'bb_track.account_edit';
      $parameters['bb_track_account'] = $billing_account->id();
    }
    $destination = ($page ?? Url::fromRoute('bb_track.account', ['bb_project' => $project->uuid()]))->toString();
    $url = static fn (array $query): Url => Url::fromRoute($route, $parameters, ['query' => $query]);
    $build = [
      '#type' => 'component',
      '#component' => 'bb_theme:button',
      '#attached' => ['library' => ['core/drupal.htmx']],
      '#props' => [
        'label' => $label,
        'href' => $url(['destination' => $destination])->toString(),
        'variant' => $variant,
        'icon_only' => $icon_only,
        'attributes' => (new Htmx())
          ->get($url(['destination' => $destination, static::WRAPPER_FORMAT_PARAMETER => static::DIALOG_FORMAT]))
          ->target('#bakers-overlay')
          ->select('dialog:not(dialog dialog)')
          ->swap('innerHTML')
          ->getAttributes(),
      ],
    ];
    if ($icon_only) {
      $build['#slots']['icon'] = [
        '#type' => 'component',
        '#component' => 'bb_theme:icon',
        '#props' => ['name' => 'plus', 'size' => 'sm'],
      ];
    }
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_track_account_edit_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?BbProjectInterface $bb_project = NULL, ?Account $bb_track_account = NULL): array {
    if ($bb_track_account instanceof Account
      && ((int) $bb_track_account->get('project_id')->target_id !== (int) $bb_project->id() || !$bb_track_account->get('active')->value)) {
      throw new NotFoundHttpException();
    }
    // A cached copy would show and check the fields of the previous variant.
    $form_state->disableCache();
    $form_state->set('project', $bb_project);
    $form_state->set('account_id', $bb_track_account?->id());
    $account = $bb_track_account ?? Account::create(['project_id' => $bb_project->id()]);
    $save = $bb_track_account ? $this->t('Save changes') : $this->t('Create billing account');
    $form['#cache']['max-age'] = 0;
    $form['#theme'] = 'bb_create_dialog';
    $form['#title'] = $bb_track_account ? $this->t('Edit billing account') : $this->t('New billing account');
    $form['#attributes']['autocomplete'] = 'off';
    $form['#pre_render'][] = [FieldErrors::class, 'keepAtFields'];
    $form[WrappedRouteRenderer::HULL_PROPERTY]['prepare'] = [FieldErrors::class, 'keepAtFields'];
    // Enter presses the first submit button of a form: that must be Save, not
    // Remove.
    $form['enter'] = [
      '#type' => 'submit',
      '#value' => $save,
      '#name' => 'enter',
      '#attributes' => ['hidden' => 'hidden', 'tabindex' => '-1'],
      '#picker_region' => 'lines',
    ];
    $form['fields'] = [
      '#picker_region' => 'lines',
      '#pre_render' => [[self::class, 'renderFields']],
      '#plain_page' => !$this->isDialogRequest(),
      'name' => [
        '#type' => 'textfield',
        '#title' => $this->t('Name'),
        '#default_value' => (string) $account->label(),
        '#required' => TRUE,
        '#required_error' => $this->t('Enter a name.'),
        '#maxlength' => 255,
        '#bb_inline_error' => TRUE,
      ],
    ] + $this->typeElements($form_state, $account) + [
      'external_id' => [
        '#type' => 'textfield',
        '#title' => $this->t('External ID'),
        '#description' => $this->t('ID in the external billing system, e.g. a Harvest project ID.'),
        '#default_value' => $account->get('external_id')->value ?? '',
        '#maxlength' => 255,
        '#bb_inline_error' => TRUE,
      ],
      'active' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Active'),
        '#default_value' => (bool) $account->get('active')->value,
        '#bb_inline_error' => TRUE,
      ],
    ];
    $form_state->set('focus', NULL);
    $form['actions'] = [
      '#type' => 'actions',
      'cancel' => [
        '#type' => 'component',
        '#component' => 'bb_theme:button',
        '#props' => [
          'variant' => 'ghost',
          'label' => (string) $this->t('Cancel'),
          'href' => $this->returnUrl()->toString(),
          'attributes' => new Attribute(['data-dialog-cancel' => 'data-dialog-cancel']),
        ],
        '#weight' => -10,
      ],
      'submit' => [
        '#type' => 'submit',
        '#value' => $save,
        '#theme_wrappers' => ['input__submit__bb_button'],
      ],
    ];
    $this->attachDialogHtmx($form);
    return $form;
  }

  /**
   * The type, its kind of budget or fee, and the fields both show.
   *
   * @return array<string, array<string, mixed>>
   *   Form elements billing_type, kind and terms.
   */
  private function typeElements(FormStateInterface $form_state, Account $account): array {
    $stored = AccountValidation::termsOf($account);
    $locks = $this->editor->locks($account);
    $types = [
      'time_material' => $this->t('Time & materials'),
      'fixed_fee' => $this->t('Fixed fee'),
      'non_billable' => $this->t('Non-billable'),
    ];
    $type = $this->choice($form_state, 'billing_type', $types, $stored);
    $budgets = ['none' => $this->t('No budget'), 'hours' => $this->t('Hours'), 'amount' => $this->t('Amount')];
    [$name, $title, $kinds] = match ($type) {
      'fixed_fee' => ['fee_kind', $this->t('Fee'), [
        'single' => $this->t('Single'),
        'milestones' => $this->t('Milestones'),
        'monthly' => $this->t('Monthly'),
      ],
      ],
      'non_billable' => ['budget_kind', $this->t('Budget'), array_slice($budgets, 0, 2)],
      default => ['budget_kind', $this->t('Budget'), $budgets],
    };
    $kind = $this->choice($form_state, $name, $kinds, $stored);
    $segments = fn (string $name, TranslatableMarkup $title, array $options, string $value): array => [
      '#type' => 'radios',
      '#title' => $title,
      '#options' => $options,
      '#default_value' => $value,
      '#pre_render' => [],
      '#theme_wrappers' => ['radios__segmented'],
      '#bb_inline_error' => TRUE,
    ] + $this->lock($form_state, $name, $locks[$name] ?? NULL);
    $choice = $segments($name, $title, $kinds, $kind);
    $this->refresh($name, '#' . self::TERMS_ID)->applyTo($choice);
    $elements = [
      'billing_type' => $segments('billing_type', $this->t('Type'), $types, $type),
      'kind' => [
        '#type' => 'container',
        '#attributes' => ['id' => self::KIND_ID],
        $name => $choice,
      ],
      'terms' => [
        '#type' => 'container',
        '#attributes' => ['id' => self::TERMS_ID],
        // The fields the browser shows; see isSwitched().
        'variant' => ['#type' => 'hidden', '#value' => $type . ':' . $kind],
      ] + $this->termElements($form_state, $account, $type === 'fixed_fee' ? $kind : $type, $kind, $locks),
    ];
    $this->refresh('billing_type', '#' . self::TERMS_ID)->selectOob('#' . self::KIND_ID . ':outerHTML')->applyTo($elements['billing_type']);
    return $elements;
  }

  /**
   * The fields of one type or kind of fee, with the sentence explaining it.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Form state.
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account.
   * @param string $shape
   *   The type, or the kind of a fixed fee.
   * @param string $kind
   *   The kind of budget or fee.
   * @param array<string, string> $locks
   *   Reasons of locked fields.
   *
   * @return array<string, array<string, mixed>>
   *   Form elements, terms keyed by field name.
   */
  private function termElements(FormStateInterface $form_state, Account $account, string $shape, string $kind, array $locks): array {
    $stored = AccountValidation::termsOf($account);
    $field = fn (string $name, TranslatableMarkup $title, array $element): array => $element + [
      '#title' => $title,
      '#default_value' => self::plain($stored[$name]),
      '#bb_width' => 'narrow',
      '#bb_inline_error' => TRUE,
    ] + $this->lock($form_state, $name, $locks[$name] ?? NULL);
    $required = ['#required' => TRUE];
    $rate = $field('hourly_rate', $shape === 'single' ? $this->t('Internal hourly rate in €') : $this->t('Hourly rate in €'), self::amount());
    $budget = $kind === 'none' ? [] : [
      'budget_value' => $field('budget_value', $kind === 'hours' ? $this->t('Budget in hours') : $this->t('Budget in €'), $required + self::amount()),
      'budget_resets_monthly' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Budget resets every month'),
        '#default_value' => $stored['budget_resets_monthly'],
        '#bb_inline_error' => TRUE,
      ],
    ];
    $month = ['#type' => 'date', '#attributes' => ['type' => 'month', 'placeholder' => 'YYYY-MM']];
    return match ($shape) {
      'single' => [
        'fixed_fee' => $field('fixed_fee', $this->t('Fee in €'), $required + self::amount()),
        'fee_planned' => $field('fee_planned', $this->t('Planned billing'), ['#type' => 'date']),
        'hourly_rate' => $rate,
        'note' => self::note($this->t('The fee is ready to bill as one amount once you release it on the account page, after the customer has accepted the project. The internal rate only measures use against the fee.')),
      ],
      'milestones' => [
        'milestones' => $this->milestoneElements($form_state, $account, $locks),
        'note' => self::note($this->t('The milestone fees are the budget. A milestone is ready to bill once you release it on the account page, after the customer has accepted it; the planned date does not release it. Recorded time counts towards the milestone of its ticket, at the hourly rate.')),
        'hourly_rate' => $rate,
      ],
      'monthly' => [
        'fixed_fee' => $field('fixed_fee', $this->t('Fee per month in €'), $required + self::amount()),
        'month_first' => $field('month_first', $this->t('First month'), $required + $month),
        'month_last' => $field('month_last', $this->t('Last month'), $month),
        'hourly_rate' => $rate,
        'note' => self::note($this->t("Each month is ready to bill once it has ended, without a release. The monthly fee is also the month's budget. Leave the last month empty for an open-ended agreement.")),
      ],
      'non_billable' => $budget + [
        'note' => self::note($this->t('Time on this account is never billed and has no rate.')),
      ],
      default => ['hourly_rate' => $rate] + $budget + [
        'note' => self::note($this->t('Recorded time is billed at the hourly rate. The budget only warns; red marks an exceeded budget.')),
      ],
    };
  }

  /**
   * One row per milestone: the posted ones, at first the stored ones.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Form state.
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account.
   * @param array<string, string> $locks
   *   Reasons of locked rows.
   *
   * @return array<string, mixed>
   *   Elements by milestone UUID or new UUID, and the add button.
   */
  private function milestoneElements(FormStateInterface $form_state, Account $account, array $locks): array {
    $stored = [];
    foreach ($this->fees->milestoneFees($account) as $fee) {
      $milestone = $fee->get('milestone_id')->entity;
      assert($milestone instanceof BbMilestone);
      $stored[(string) $milestone->uuid()] = [
        'name' => (string) $milestone->getName(),
        'fee' => self::plain($fee->get('fee')->value),
        'date' => (string) $milestone->getDate(),
      ];
    }
    $input = $form_state->getUserInput();
    if (isset($input['milestones'])) {
      // Drop what no browser posts: Form API fails on it.
      $input['milestones'] = array_filter(
        (array) $input['milestones'],
        static fn (mixed $row, int|string $key): bool => is_array($row) && array_filter($row, is_array(...)) === [] && Uuid::isValid((string) $key),
        ARRAY_FILTER_USE_BOTH,
      );
      $form_state->setUserInput($input);
    }
    $rows = [];
    $cents = [];
    foreach ($input['milestones'] ?? array_map(static fn (): array => [], $stored) as $key => $posted) {
      $rows[$key] = ['removed' => ['#type' => 'hidden', '#default_value' => '0']];
      if (empty($posted['removed'])) {
        $row = $stored[$key] ?? ['name' => '', 'fee' => '', 'date' => ''];
        $rows[$key] += $this->rowElements($form_state, $key, count($cents) + 1, $row, $locks);
        $amount = $posted['fee'] ?? $row['fee'];
        $cents[] = is_numeric($amount) ? (int) round((float) $amount * 100) : 0;
      }
    }
    $sum = array_sum($cents);
    return [
      '#tree' => TRUE,
      '#summary' => $this->formatPlural(count($cents), '1 milestone', '@count milestones') . ' · €' . number_format($sum / 100, $sum % 100 === 0 ? 0 : 2),
    ] + $rows + [
      'add' => [
        '#type' => 'submit',
        '#value' => $this->t('Add milestone'),
        '#name' => 'add_milestone',
        '#submit' => ['::addMilestone'],
        '#limit_validation_errors' => [],
        '#theme_wrappers' => ['input__submit__bb_button'],
        '#bb_variant' => 'ghost',
        '#bb_icon' => 'plus',
        '#attributes' => ['formnovalidate' => 'formnovalidate'] + ($form_state->get('focus') === 'add' ? ['autofocus' => 'autofocus'] : []),
      ],
    ];
  }

  /**
   * The visible controls of one milestone row.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Form state.
   * @param string $key
   *   Milestone UUID or new UUID.
   * @param int $number
   *   The row's position.
   * @param array{name: string, fee: string, date: string} $row
   *   The stored values.
   * @param array<string, string> $locks
   *   Reasons of locked rows and fields.
   *
   * @return array<string, mixed>
   *   Elements name, fee, date and, unless locked, remove.
   */
  private function rowElements(FormStateInterface $form_state, string $key, int $number, array $row, array $locks): array {
    $lock = $locks["milestones][$key"] ?? NULL;
    $name_lock = $lock ?? $locks["milestones][$key][name"] ?? NULL;
    $posted = $form_state->getUserInput()['milestones'][$key] ?? [];
    $field = fn (string $name, TranslatableMarkup $title, array $element): array => $element + [
      '#title' => $title,
      '#title_display' => 'invisible',
      '#default_value' => $row[$name],
      '#bb_inline_error' => TRUE,
      '#disabled' => ($lock ?? $locks["milestones][$key][$name"] ?? NULL) !== NULL && !isset($posted[$name]),
    ];
    $elements = [
      '#label' => (string) $this->t('Milestone @number', ['@number' => $number]),
      'name' => $field('name', $this->t('Milestone'), [
        '#type' => 'textfield',
        '#maxlength' => 255,
        '#required' => TRUE,
        '#required_error' => $this->t('Enter a milestone.'),
        '#attributes' => $form_state->get('focus') === $key ? ['autofocus' => 'autofocus'] : [],
        // The reason stands once, under the name.
      ] + ($name_lock !== NULL && !isset($posted['name']) ? ['#description' => Html::escape($name_lock)] : [])),
      'fee' => $field('fee', $this->t('Fee in €'), [
        '#required' => TRUE,
        '#required_error' => AccountValidation::feeError(NULL),
      ] + self::amount()),
      'date' => $field('date', $this->t('Planned'), ['#type' => 'date']),
    ];
    $this->refresh("milestones[$key][fee]", '[data-form-rows-summary]')->applyTo($elements['fee']);
    if ($lock !== NULL && !isset($posted['name'])) {
      return $elements;
    }
    $name = trim((string) ($posted['name'] ?? $row['name']));
    $elements['remove'] = [
      '#type' => 'submit',
      '#value' => '×',
      '#name' => 'remove_' . $key,
      '#row_key' => $key,
      '#submit' => ['::removeMilestone'],
      '#limit_validation_errors' => [],
      '#theme_wrappers' => ['input__submit__bb_button'],
      '#bb_variant' => 'ghost',
      '#attributes' => [
        'aria-label' => PlainTextOutput::renderFromHtml($this->t('Remove milestone @name', ['@name' => $name === '' ? $number : $name])),
        'formnovalidate' => 'formnovalidate',
      ],
    ];
    return $elements;
  }

  /**
   * A quiet line of text.
   *
   * @return array<string, mixed>
   *   A component render array.
   */
  private static function note(TranslatableMarkup $text): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:text',
      '#props' => ['text' => (string) $text, 'size' => 'meta', 'tone' => 'light'],
    ];
  }

  /**
   * A field for an amount or hours.
   *
   * @return array<string, mixed>
   *   A number element.
   */
  private static function amount(): array {
    return ['#type' => 'number', '#step' => '0.01', '#min' => 0, '#max' => 9999999999.99];
  }

  /**
   * A stored value as a person types it: 58080, not 58080.00.
   */
  private static function plain(?string $value): string {
    return preg_replace('/\.00$/', '', (string) $value);
  }

  /**
   * Disables a locked field and says why.
   *
   * What the browser just posted stays editable, also when the field was locked
   * only after the dialog opened: the editor refuses the change, while Form API
   * would replace the typed value of a disabled control by the stored one.
   *
   * @return array<string, mixed>
   *   Element properties.
   */
  private function lock(FormStateInterface $form_state, string $name, ?string $reason): array {
    return $reason === NULL || isset($form_state->getUserInput()[$name]) ? [] : [
      '#disabled' => TRUE,
      '#description' => $reason,
    ];
  }

  /**
   * The posted choice if it is an option, else the stored one, else the first.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state; a posted choice of another type is replaced.
   * @param string $name
   *   The field.
   * @param array<string, \Drupal\Core\StringTranslation\TranslatableMarkup> $options
   *   The options.
   * @param array<string, mixed> $stored
   *   The stored terms.
   */
  private function choice(FormStateInterface $form_state, string $name, array $options, array $stored): string {
    $input = $form_state->getUserInput();
    $posted = $input[$name] ?? NULL;
    if (is_string($posted) && isset($options[$posted])) {
      return $posted;
    }
    $choice = isset($options[$stored[$name] ?? '']) ? $stored[$name] : (string) array_key_first($options);
    if ($posted !== NULL) {
      $form_state->setUserInput([$name => $choice] + $input);
    }
    return $choice;
  }

  /**
   * An htmx post re-rendering one part of the form when a field changes.
   *
   * As in BbTicketCreateForm: posts to the url the form posts to and names
   * the trigger, so the refresh runs no submit and reports no errors.
   */
  private function refresh(string $name, string $target): Htmx {
    $htmx = (new Htmx())
      ->post($this->isDialogRequest() ? $this->dialogPostUrl() : Url::fromUserInput($this->getRequest()->getPathInfo()))
      ->trigger('change')
      ->vals(['_triggering_element_name' => $name])
      ->select($target)
      ->target($target)
      ->swap('outerHTML')
      // Not the form's: a Save clicked right after typing must not be dropped.
      ->sync('this:replace');
    if (!$this->isDialogRequest()) {
      $htmx->onlyMainContent();
    }
    return $htmx;
  }

  /**
   * Lays the processed controls out with the theme's components.
   *
   * @param array<string, mixed> $element
   *   The `fields` element.
   *
   * @return array<string, mixed>
   *   The element with everything in one zone.
   */
  public static function renderFields(array $element): array {
    $zone = static fn (array $content, array $props = []): array => [
      '#type' => 'component',
      '#component' => 'bb_theme:zone',
      '#props' => $props + ['inset' => 'none', 'gap' => 'md'],
      '#slots' => ['content' => $content],
      // Form API numbered the controls: a zone takes the place of its first.
      '#weight' => $content[0]['#weight'] ?? 0,
    ];
    if ($element['#plain_page']) {
      self::leaveRequiredToServer($element['terms']);
    }
    $row = ['gap' => 'lg', 'direction' => 'row'];
    $fields = [];
    foreach (Element::children($element['terms']) as $key) {
      $fields[$key] = $key === 'milestones' ? self::renderRows($element['terms'][$key]) : $element['terms'][$key];
      unset($element['terms'][$key]);
    }
    if (isset($fields['month_first'])) {
      $fields['month_first'] = $zone([$fields['month_first'], $fields['month_last']], $row);
      unset($fields['month_last']);
    }
    $element['terms']['content'] = $zone(array_values($fields));
    $element['content'] = $zone([
      $element['name'],
      $zone([$element['billing_type'], $element['kind']], $row),
      $element['terms'],
      $element['external_id'],
      $element['active'],
    ]);
    unset($element['name'], $element['billing_type'], $element['kind'], $element['terms'], $element['external_id'], $element['active']);
    return $element;
  }

  /**
   * Keeps the browser from holding back Save for an empty field.
   *
   * Without JavaScript, Save is also what leaves a type for another one.
   */
  private static function leaveRequiredToServer(array &$element): void {
    foreach (Element::children($element) as $key) {
      if (!empty($element[$key]['#required'])) {
        $element[$key]['#required'] = FALSE;
        $element[$key]['#attributes']['aria-required'] = 'true';
      }
      self::leaveRequiredToServer($element[$key]);
    }
  }

  /**
   * Hands the milestone rows to the row components.
   *
   * @param array<string, mixed> $element
   *   The `milestones` element.
   *
   * @return array<string, mixed>
   *   The element with its rows in one component.
   */
  private static function renderRows(array $element): array {
    $head = ['wide' => (string) t('Milestone'), 'narrow' => (string) t('Fee in €'), 'date' => (string) t('Planned')];
    $lines = [];
    foreach (Element::children($element) as $key) {
      $row = &$element[$key];
      if (!isset($row['fee'])) {
        continue;
      }
      $lines[] = [
        '#type' => 'component',
        '#component' => 'bb_theme:form_entry',
        '#props' => ['label' => $row['#label'], 'layout' => 'line', 'captions' => $head],
        '#slots' => [
          'wide' => $row['name'],
          'narrow' => $row['fee'],
          'date' => $row['date'],
        ] + array_intersect_key($row, ['remove' => TRUE]),
      ];
      // The hidden field stays where it is.
      unset($row['name'], $row['fee'], $row['date'], $row['remove']);
    }
    unset($row);
    $element['content'] = [
      '#type' => 'component',
      '#component' => 'bb_theme:form_rows',
      '#props' => [
        'label' => (string) t('Milestones'),
        'layout' => 'lines',
        'head' => $head,
        'summary' => $element['#summary'],
      ],
      '#slots' => ['entries' => $lines, 'add' => $element['add']],
    ];
    unset($element['add']);
    return $element;
  }

  /**
   * Adds an empty milestone row to the form.
   *
   * @SuppressWarnings("PHPMD.UnusedFormalParameter")
   */
  public function addMilestone(array &$form, FormStateInterface $form_state): void {
    $input = $form_state->getUserInput();
    $key = $this->uuid->generate();
    $input['milestones'][$key] = ['removed' => '0', 'name' => '', 'fee' => '', 'date' => ''];
    $form_state->setUserInput($input)->set('focus', $key)->setRebuild();
  }

  /**
   * Takes a row out of the form; Save drops a stored fee.
   *
   * @SuppressWarnings("PHPMD.UnusedFormalParameter")
   */
  public function removeMilestone(array &$form, FormStateInterface $form_state): void {
    $input = $form_state->getUserInput();
    $input['milestones'][$form_state->getTriggeringElement()['#row_key']]['removed'] = '1';
    $form_state->setUserInput($input)->set('focus', 'add')->setRebuild();
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (self::isSwitched($form, $form_state)) {
      $form_state->clearErrors();
      return;
    }
    $project = $form_state->get('project');
    assert($project instanceof BbProjectInterface);
    $errors = $this->editor->check($project, self::accountId($form_state), $this->values($form, $form_state), $this->rows($form_state));
    foreach ($errors as $name => $message) {
      $form_state->setErrorByName($name === '' ? 'account' : $name, $message);
    }
    self::focusFirstError($form['fields'], $form_state);
  }

  /**
   * Whether type or kind changed since the browser got its fields.
   *
   * Without JavaScript, or when Save is faster than the refresh.
   */
  private static function isSwitched(array $form, FormStateInterface $form_state): bool {
    $shown = $form_state->getUserInput()['variant'] ?? NULL;
    return $shown !== NULL && $shown !== $form['fields']['terms']['variant']['#value'];
  }

  /**
   * The edited account's id, or NULL for a new one.
   */
  private static function accountId(FormStateInterface $form_state): ?int {
    $id = $form_state->get('account_id');
    return $id === NULL ? NULL : (int) $id;
  }

  /**
   * Gives the first refused control the focus.
   */
  private static function focusFirstError(array &$element, FormStateInterface $form_state): bool {
    foreach (Element::children($element) as $key) {
      $child = &$element[$key];
      if (!empty($child['#bb_inline_error'])) {
        if ($form_state->getError($child) !== NULL) {
          // The tabindex lets a group of radios take it.
          $child['#attributes'] = ['autofocus' => 'autofocus'] + ($child['#type'] === 'radios' ? ['tabindex' => '-1'] : []) + ($child['#attributes'] ?? []);
          return TRUE;
        }
        continue;
      }
      if (self::focusFirstError($child, $form_state)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Name, external ID, active and the terms the dialog shows.
   *
   * @return array<string, mixed>
   *   Values as AccountEditor takes them; terms of another type are left out.
   */
  private function values(array $form, FormStateInterface $form_state): array {
    $values = [
      'name' => (string) $form_state->getValue('name'),
      'external_id' => (string) $form_state->getValue('external_id'),
      'active' => (bool) $form_state->getValue('active'),
    ];
    $shown = [
      'billing_type',
      ...Element::children($form['fields']['kind']),
      ...Element::children($form['fields']['terms']),
    ];
    foreach (array_intersect(AccountValidation::TERMS, $shown) as $name) {
      $value = $form_state->getValue($name);
      $values[$name] = match (TRUE) {
        $name === 'budget_resets_monthly' => (bool) $value,
        $value === NULL || $value === '' => NULL,
        default => (string) $value,
      };
    }
    return $values;
  }

  /**
   * The posted milestone rows.
   *
   * @return array<string, PostedRow>
   *   Rows by milestone UUID or new UUID.
   */
  private function rows(FormStateInterface $form_state): array {
    $rows = array_filter((array) $form_state->getValue('milestones'), is_array(...));
    return array_map(static fn (array $row): array => [
      'name' => (string) ($row['name'] ?? ''),
      'fee' => (string) ($row['fee'] ?? ''),
      'date' => (string) ($row['date'] ?? ''),
      'removed' => !empty($row['removed']),
    ], $rows);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if (self::isSwitched($form, $form_state)) {
      $form_state->setRebuild();
      return;
    }
    $project = $form_state->get('project');
    assert($project instanceof BbProjectInterface);
    $id = self::accountId($form_state);
    try {
      $errors = $this->editor->apply($project, $id, $this->values($form, $form_state), $this->rows($form_state));
    }
    // A busy account lock, or a database error: logged, never shown raw.
    catch (\Throwable $error) {
      $this->logger('bb_track')->error('Billing account write failed: @message', ['@message' => $error->getMessage()]);
      $errors = [(string) $this->t('The billing account could not be saved. Refresh and retry.')];
    }
    if ($errors !== []) {
      // Changed since validation: the form stays open with what was typed.
      foreach (array_unique($errors) as $message) {
        $this->messenger()->addError($message);
      }
      $form_state->setRebuild();
      return;
    }
    $this->messenger()->addStatus($id === NULL
      ? new TranslatableMarkup('Billing account created.')
      : new TranslatableMarkup('Billing account saved. Existing bookings keep their account.'));
    $this->respondAtReturnUrl($form_state);
  }

}
