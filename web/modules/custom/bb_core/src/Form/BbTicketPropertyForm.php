<?php

declare(strict_types=1);

namespace Drupal\bb_core\Form;

use Drupal\Component\Utility\Unicode;
use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\Plugin\Field\FieldWidget\StringTextfieldWidget;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Plugin\Field\FieldWidget\DurationWidget;
use Drupal\bb_core\Plugin\Field\FieldWidget\PickerWidgetInterface;
use Drupal\bb_core\Ticket\TicketInspectorRows;
use Drupal\bb_core\Ticket\TicketLinkGroups;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Saves the configured ticket property widgets without overwriting edits.
 */
final class BbTicketPropertyForm extends BbPropertyFormBase implements TrustedCallbackInterface {

  use OriginFormTrait;
  use ProjectScopedRelationsTrait;

  /**
   * The current ticket.
   *
   * @var \Drupal\bb_core\Entity\BbTicketInterface
   */
  protected $entity;

  /**
   * Formats properties that the visitor cannot edit.
   */
  protected TicketInspectorRows $inspectorRows;

  /**
   * Renders typed inputs into their rows' markup.
   */
  protected RendererInterface $renderer;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->inspectorRows = $container->get('bb_core.ticket_inspector_rows');
    $form->renderer = $container->get('renderer');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    if (isset($form['property_baseline'])) {
      $form['#after_build'][] = '::prepareSurface';
      $form['#property_fields'] = array_keys($this->getFormDisplay($form_state)->getComponents());
      $form['#pre_render'][] = [$this, 'renderInlineInputs'];
      $form['#pre_render'][] = [$this, 'keepFieldErrorsAtTheirField'];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['renderInlineInputs', 'keepFieldErrorsAtTheirField'];
  }

  /**
   * Turns each row's typed input into markup, as a `rendered` cell requires.
   *
   * Pre-render callback: the row carries the processed element until the
   * form renders, so a refused save can still lay it out again.
   *
   * @param array<string, mixed> $element
   *   The form.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function renderInlineInputs(array $element): array {
    foreach (array_keys(TicketInspectorRows::PROPERTY_BLOCKS) as $block) {
      if (!isset($element['inspector'][$block]['#slots']['content'])) {
        continue;
      }
      $lists = &$element['inspector'][$block]['#slots']['content'];
      // Relations: the collapsible inside its ruled zone.
      if (isset($lists['#component'])) {
        $lists = &$lists['#slots']['content'];
      }
      foreach (array_keys($lists) as $index) {
        foreach ($lists[$index]['#props']['items'] ?? [] as $key => $item) {
          $markup = $item['cells']['value']['markup'] ?? NULL;
          if (is_array($markup)) {
            $lists[$index]['#props']['items'][$key]['cells']['value']['markup'] = $this->renderer->render($markup);
          }
          foreach ($item['cells']['value']['value_markups'] ?? [] as $value => $person) {
            $lists[$index]['#props']['items'][$key]['cells']['value']['value_markups'][$value] = $this->renderer->render($person);
          }
        }
      }
      unset($lists);
    }
    return $element;
  }

  /**
   * {@inheritdoc}
   *
   * Saving yourself in or out of Reviewers reloads the ticket: the Reviews
   * block beside this form offers Write a review by that membership, and the
   * Save swaps only this form.
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $baseline = $form_state->get('property_baseline');
    $result = parent::save($form, $form_state);
    if ($result && $baseline instanceof BbTicketInterface && $this->isReviewer($baseline) !== $this->isReviewer($this->entity)) {
      TicketNavigation::finishAt($this->entity->toUrl(), $form_state, $this->getRequest());
    }
    return $result;
  }

  /**
   * Whether the visitor is one of the ticket's reviewers.
   */
  private function isReviewer(BbTicketInterface $ticket): bool {
    return in_array((string) $this->currentUser()->id(), array_column($ticket->get('reviewers')->getValue(), 'target_id'), FALSE);
  }

  /**
   * {@inheritdoc}
   */
  protected function autosaves(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  protected function readOnly(): array {
    $rows = $this->inspectorRows->build($this->entity);
    return $this->withLinks($this->inspectorRows->propertiesBlock($rows), $rows, $this->entity);
  }

  /**
   * Lays the configured widgets out as the Properties block's labelled rows.
   *
   * An editable picker is its row's value cell; fields the visitor may not
   * edit render as read-only rows. A picker says "Saved" after its field was
   * just written, or the error that refused it; so does a typed duration or
   * URL.
   */
  public function prepareSurface(array $element, FormStateInterface $form_state, ?BbTicketInterface $entity = NULL): array {
    $entity ??= $this->buildEntity($element, $form_state);
    $display = $this->getFormDisplay($form_state);
    $rows = $this->inspectorRows->build($entity);
    $statuses = $this->fieldStatuses($form_state);
    foreach (array_keys($display->getComponents()) as $field) {
      $widget = $display->getRenderer($field);
      $typed = $widget instanceof DurationWidget || $widget instanceof StringTextfieldWidget;
      if (!isset($element[$field]) || !($widget instanceof PickerWidgetInterface || $typed) || !isset($rows[$field])) {
        continue;
      }
      if (!$entity->get($field)->access('edit') || !$entity->get($field)->access('view')) {
        $element[$field]['#printed'] = TRUE;
        continue;
      }
      $shown = $rows[$field]['cells']['value'] ?? [];
      // The control shows every value: the read-only chips after the first go.
      $rows[$field]['cells'] = array_filter($rows[$field]['cells'], static fn (string $cell): bool => !str_starts_with($cell, 'value_'), ARRAY_FILTER_USE_KEY);
      $rows[$field]['cells']['value'] = $typed
        ? ['kind' => 'rendered', 'markup' => $this->inlineInput($element[$field], $statuses[$field] ?? NULL, $shown, $widget instanceof DurationWidget)]
        : $this->pickerCell($widget, $entity, $field, $element[$field], $statuses[$field] ?? NULL);
      $element[$field]['#printed'] = TRUE;
    }
    // `#parents` lets the form error handler walk this display-only element
    // after a rejected save.
    $element['inspector'] = self::displayOnly($this->withLinks($this->inspectorRows->propertiesBlock($rows), $rows, $entity)) + [
      '#weight' => -100,
      '#parents' => ['inspector'],
    ];
    return $element;
  }

  /**
   * Gives each display-only block its place in the form tree.
   *
   * @param array<string, mixed> $blocks
   *   The inspector's blocks, keyed by name.
   *
   * @return array<string, mixed>
   *   The blocks, each with `#parents` and `#array_parents`.
   */
  private static function displayOnly(array $blocks): array {
    foreach (Element::children($blocks) as $block) {
      $blocks[$block]['#parents'] = ['inspector', $block];
      $blocks[$block]['#array_parents'] = ['inspector', $block];
    }
    return $blocks;
  }

  /**
   * The rail's blocks in order: properties, a rule, Links, a rule, Relations.
   *
   * Relations is collapsed and also holds what the Related group showed: the
   * sub-tickets and the referenced tickets.
   *
   * @param array<string, mixed> $blocks
   *   The blocks as TicketInspectorRows::propertiesBlock() returns them.
   * @param array<string, array<string, mixed>> $rows
   *   The `list` items keyed by field, as TicketInspectorRows::build()
   *   returns them.
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   *
   * @return array<string, mixed>
   *   The blocks keyed `properties`, `links` and `relations`, each when it
   *   has something to show.
   */
  private function withLinks(array $blocks, array $rows, BbTicketInterface $ticket): array {
    $ordered = array_diff_key($blocks, ['relations' => TRUE]);
    $links = TicketLinkGroups::build($ticket->get('links')->access('view') ? $ticket->get('links')->getValue() : []);
    if ($links !== []) {
      $ordered['links'] = self::ruled($links[0]);
    }
    if (isset($blocks['relations'])) {
      $blocks['relations']['#slots']['content'][] = [
        '#type' => 'view',
        '#name' => 'ticket_relations',
        '#display_id' => 'sub_tickets',
        '#arguments' => [(string) $ticket->id()],
      ];
      $blocks['relations']['#slots']['content'][] = $this->inspectorRows->groupRows('relations', $rows);
      $ordered['relations'] = self::ruled($blocks['relations']);
    }
    return $ordered;
  }

  /**
   * A block after a divider, as the inspector separates its own blocks.
   *
   * @param array<string, mixed> $block
   *   The block.
   *
   * @return array<string, mixed>
   *   A ruled `zone` holding it.
   */
  private static function ruled(array $block): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:zone',
      '#props' => ['inset' => 'none', 'gap' => 'sm', 'columns' => 1, 'rule' => TRUE],
      '#slots' => ['content' => $block],
    ];
  }

  /**
   * An editable picker as its row's value cell.
   *
   * @param \Drupal\bb_core\Plugin\Field\FieldWidget\PickerWidgetInterface $widget
   *   The field's picker widget.
   * @param \Drupal\bb_core\Entity\BbTicketInterface $entity
   *   The ticket as edited.
   * @param string $field
   *   The field name.
   * @param array<string, mixed> $element
   *   The processed widget.
   * @param array{status: string, invalid: bool}|null $status
   *   What the last write did to the field.
   *
   * @return array<string, mixed>
   *   The picker cell.
   */
  private function pickerCell(PickerWidgetInterface $widget, BbTicketInterface $entity, string $field, array $element, ?array $status): array {
    $picker = $widget->pickerElement($entity->get($field));
    $props = $field === 'ticket_type' ? self::capitalised($picker['#props']) : $picker['#props'];
    return [
      'kind' => 'picker',
      'name' => $field,
      'picker_id' => $element['widget']['#id'] ?? 'property-' . $field,
      'label' => $props['label'],
      'icon' => $props['icon'] ?? '',
      'multiple' => $entity->get($field)->getFieldDefinition()->getFieldStorageDefinition()->isMultiple(),
      'value_labels' => $props['value_labels'] ?? (isset($props['value_label']) && $props['value_label'] !== '' ? [$props['value_label']] : []),
      'options' => $props['options'] ?? [],
      'clearable' => $props['clearable'] ?? FALSE,
      'clear_label' => $props['clear_label'] ?? '',
      'creatable' => $props['creatable'] ?? FALSE,
      'create_label' => $props['create_label'] ?? '',
      'searchable' => $props['searchable'] ?? FALSE,
      'selected_chips' => $props['selected_chips'] ?? FALSE,
      'selected' => $props['selected'] ?? [],
      // The rail's look: value and chevron, people as avatar and name.
      'bare' => TRUE,
      // A runner's name is a machine identifier.
      'mono' => $field === 'conductor_id',
      'values' => $props['values'] ?? [],
      'value_markups' => $picker['#value_markups'] ?? [],
      'open' => FALSE,
      'autosave' => $this->autosaves(),
    ] + ($status ?? ['status' => '', 'invalid' => FALSE]);
  }

  /**
   * The type picker's labels capitalised.
   *
   * Type names are lower-case API values ("feature"); people read "Feature".
   *
   * @param array<string, mixed> $props
   *   The picker's props.
   *
   * @return array<string, mixed>
   *   The props with capitalised option and value labels.
   */
  private static function capitalised(array $props): array {
    $upper = static fn (mixed $label): mixed => is_string($label) ? Unicode::ucfirst($label) : $label;
    foreach (['options', 'selected'] as $key) {
      foreach ($props[$key] ?? [] as $index => $row) {
        $props[$key][$index]['label'] = $upper($row['label'] ?? '');
      }
    }
    // Only what the picker set: an added empty value_labels hides value_label.
    foreach (['value_labels', 'value_label'] as $key) {
      if (isset($props[$key])) {
        $props[$key] = is_array($props[$key]) ? array_map($upper, $props[$key]) : $upper($props[$key]);
      }
    }
    return $props;
  }

  /**
   * A typed widget as its row's value: the row's label names it.
   *
   * @param array<string, mixed> $widget
   *   The processed widget of a single-value field.
   * @param array{status: string, invalid: bool}|null $status
   *   What the last write did to the field.
   * @param array<string, mixed>|null $shown
   *   The read-only value cell: given, the input is click-to-edit text
   *   showing it ("4 h", or a faint "None").
   * @param bool $duration
   *   Whether the input takes a duration.
   *
   * @return array<string, mixed>
   *   A copy of the widget that saves on change and says how that went.
   */
  private function inlineInput(array $widget, ?array $status, ?array $shown = NULL, bool $duration = FALSE): array {
    // A second layout after a refused save copies the already hidden original.
    $widget['#printed'] = FALSE;
    $input = &$widget['widget'][0]['value'];
    $input['#title_display'] = 'invisible';
    $input['#description_display'] = 'invisible';
    // Level with the row's pickers.
    $input['#bb_size'] = 'xs';
    $input['#autosave'] = $this->autosaves();
    $input['#status'] = $status['status'] ?? '';
    $input['#invalid'] = $status['invalid'] ?? FALSE;
    if ($shown === NULL || !empty($input['#invalid'])) {
      return $widget;
    }
    $empty = ($shown['emphasis'] ?? '') === 'faint';
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:inline_edit',
      '#props' => [
        'label' => (string) ($input['#title'] ?? ''),
        'name' => (string) ($input['#name'] ?? ''),
        'type' => $duration ? 'duration' : 'text',
        'display_value' => $empty ? '' : (string) ($shown['value'] ?? ''),
        'empty_label' => $empty ? (string) ($shown['value'] ?? '') : (string) $this->t('None'),
      ],
      '#slots' => ['input' => $widget],
    ];
  }

  /**
   * Leaves an error shown at its field out of the form's messages.
   *
   * Pre-render callback: a field's outcome is said at the field only, never
   * again as a form message.
   *
   * @param array<string, mixed> $element
   *   The form.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function keepFieldErrorsAtTheirField(array $element): array {
    $shown = [];
    foreach ($element['#children_errors'] ?? [] as $key => $message) {
      if (in_array(explode('][', (string) $key)[0], $element['#property_fields'] ?? [], TRUE)) {
        $shown[] = (string) $message;
      }
    }
    foreach ($this->messenger()->deleteByType(MessengerInterface::TYPE_ERROR) ?? [] as $message) {
      if (!in_array((string) $message, $shown, TRUE)) {
        $this->messenger()->addError($message);
      }
    }
    return $element;
  }

  /**
   * What the last write did to each field: the error refusing it, or "Saved".
   *
   * "Saved" and a refusal after validation belong to the answer of that save
   * only, not to later requests of the same form.
   *
   * @return array<string, array{status: string, invalid: bool}>
   *   Field statuses keyed by field name.
   */
  private function fieldStatuses(FormStateInterface $form_state): array {
    $statuses = [];
    foreach ($form_state->getErrors() as $name => $message) {
      $statuses[explode('][', (string) $name)[0]] ??= [
        'status' => PlainTextOutput::renderFromHtml((string) $message),
        'invalid' => TRUE,
      ];
    }
    if (!$form_state->isRebuilding()) {
      return $statuses;
    }
    foreach ($form_state->get('property_refused') ?? [] as $field => $message) {
      $statuses[$field] ??= ['status' => $message, 'invalid' => TRUE];
    }
    foreach ($form_state->get('property_saved') ?? [] as $field) {
      $statuses[$field] ??= ['status' => (string) $this->t('Saved'), 'invalid' => FALSE];
    }
    return $statuses;
  }

  /**
   * {@inheritdoc}
   *
   * Newly chosen Parent and Blocked by values must be open tickets of this
   * ticket's project; relations it already holds are kept.
   */
  protected function validateProperties(ContentEntityInterface $entity, FormStateInterface $form_state): void {
    $stored = $this->entityTypeManager->getStorage('bb_ticket')->loadUnchanged($entity->id());
    assert($stored instanceof BbTicketInterface);
    $this->rejectProjectScopedRelations($this->getFormDisplay($form_state), $entity, $form_state, $stored);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): EntityInterface {
    $this->validateOrigin($form_state);
    $entity = parent::validateForm($form, $form_state);
    assert($entity instanceof BbTicketInterface);
    if ($form_state->getErrors()) {
      // Lay the rows out again, so each refused field shows its error.
      $form = $this->prepareSurface($form, $form_state, $entity);
    }
    return $entity;
  }

  /**
   * {@inheritdoc}
   */
  public function buildEntity(array $form, FormStateInterface $form_state): BbTicketInterface {
    $built = parent::buildEntity($form, $form_state);
    assert($built instanceof BbTicketInterface);
    return $built;
  }

}
