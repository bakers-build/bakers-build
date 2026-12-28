<?php

declare(strict_types=1);

namespace Drupal\bb_track\Form;

use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_track\Entity\Worklog;
use Drupal\bb_track\WorkTimeRules;

/**
 * The time form of one proposed entry.
 */
final class ProposedEntryLayout {

  use StringTranslationTrait;

  /**
   * The Duration label with its format as a hint beside it.
   */
  public static function durationTitle(): MarkupInterface {
    $build = [
      ['#plain_text' => t('Duration') . ' '],
      [
        '#type' => 'component',
        '#component' => 'bb_theme:text',
        '#props' => ['text' => (string) t('hours:minutes'), 'as' => 'span', 'size' => 'meta', 'tone' => 'light'],
      ],
    ];
    return \Drupal::service('renderer')->renderInIsolation($build);
  }

  /**
   * Arranges the controls of a proposed entry as labelled fields.
   *
   * The date is a fact here: moving a proposal to another day means removing
   * it and adding the time there.
   *
   * @param array $form
   *   The form.
   * @param \Drupal\bb_track\Entity\Worklog $entry
   *   The proposed row.
   */
  public function arrange(array &$form, Worklog $entry): void {
    $form['#title'] = $this->t('Proposed entry');
    $form['#pre_render'][] = [FieldErrors::class, 'keepAtFields'];
    $form['work_date'] = ['#type' => 'value', '#value' => $entry->get('work_date')->value];
    $form['duration']['#title'] = self::durationTitle();
    $form['duration']['#required_error'] = WorkTimeRules::durationError('');
    unset($form['duration']['#description']);
    $form['description']['#required_error'] = WorkTimeRules::descriptionError('');
    $form['description']['#rows'] = 2;
    foreach (['duration', 'description', 'non_billable'] as $name) {
      $form[$name]['#bb_inline_error'] = TRUE;
    }
    $form['assignment'] = ['#type' => 'container', '#theme_wrappers' => ['container__worklog_fields']];
    $form['target'] = [
      '#type' => 'container',
      '#theme_wrappers' => ['container__worklog_fields'],
      '#bb_columns' => 2,
      '#group' => 'assignment',
    ];
    foreach (['project', 'ticket_wrapper'] as $name) {
      $form[$name]['#group'] = 'target';
    }
    $form['project']['#picker_appearance'] = $form['ticket_wrapper']['ticket']['#picker_appearance'] = 'facet';
    // The form adds the account, apart from the ticket to span both columns.
    $form['account_wrapper'] = [
      '#type' => 'container',
      '#attributes' => ['id' => 'bakers-track-account'],
      '#group' => 'assignment',
    ];
    $form['non_billable']['#group'] = 'assignment';
    $source = $this->source($entry);
    if ($source !== []) {
      $form['source'] = ['#type' => 'container', '#group' => 'assignment', 'block' => $source];
    }
    foreach (['duration', 'description', 'assignment', 'target', 'account_wrapper', 'non_billable', 'source'] as $delta => $name) {
      if (isset($form[$name])) {
        $form[$name]['#weight'] = $delta - 40;
      }
    }
    $form['actions']['submit']['#value'] = $this->t('Apply');
    if (isset($form['delete'])) {
      $form['delete']['#props']['label'] = (string) $this->t('Remove entry');
    }
  }

  /**
   * Where a proposed entry comes from; nothing without a stored source.
   *
   * @return array<string, mixed>
   *   A render array, or none.
   */
  private function source(Worklog $entry): array {
    $sources = $entry->sources();
    if ($sources === []) {
      return [];
    }
    $text = static fn (string $text, array $props = []): array => [
      '#type' => 'component',
      '#component' => 'bb_theme:text',
      '#props' => ['text' => $text] + $props,
    ];
    $zone = static fn (array $props, array $content): array => [
      '#type' => 'component',
      '#component' => 'bb_theme:zone',
      '#props' => $props + ['inset' => 'none', 'gap' => 'sm'],
      '#slots' => ['content' => $content],
    ];
    $quiet = ['size' => 'meta', 'tone' => 'light'];
    $ticket = $entry->get('ticket_id')->entity;
    $estimate = $ticket instanceof BbTicketInterface
      ? $this->t('Estimated from your activity on @ticket that day. Run time is not counted as your time.', ['@ticket' => $ticket->getIdentifier()])
      : $this->t('Estimated from your activity that day. Run time is not counted as your time.');
    $lines = [];
    foreach ($sources as $source) {
      $lines[] = $zone(['direction' => 'row'], [
        $text($source['source_system'] . ' ·', ['as' => 'span'] + $quiet),
        [
          '#type' => 'component',
          '#component' => 'bb_theme:badge',
          '#props' => ['label' => $source['source_key'], 'mono' => TRUE, 'plain' => TRUE],
        ],
      ]);
    }
    return $zone(['rule' => TRUE], [
      $text((string) $this->t('Source'), ['tone' => 'strong']),
      ...$lines,
      $text((string) $estimate, $quiet),
    ]);
  }

}
