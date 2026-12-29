<?php

declare(strict_types=1);

namespace Drupal\bb_track\Statistics;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\bb_core\Inspector\InspectorRows;
use Drupal\bb_core\Time\BbDate;

/**
 * The Properties rail of a billing sheet; an empty value reads "—".
 */
final class BillingSheetProperties extends InspectorRows {

  use StringTranslationTrait;

  public function __construct(private readonly BbDate $dates) {}

  /**
   * The rail.
   *
   * @param array<string, mixed> $read
   *   The sheet as BillingSheets::read() gives it.
   *
   * @return array<string, mixed>
   *   The `bb_theme:inspector` render array.
   */
  public function build(array $read): array {
    $rate = $read['totals']['rate'];
    $heading = (string) $this->t('Properties');
    $rows = [
      'account' => $this->row((string) $this->t('Account'), [
        'kind' => 'stack',
        'lines' => [
          [$this->text((string) $read['account']['name'])],
          [$this->badge(BillingSheetFormat::type($read), 'neutral', ['outlined' => TRUE])],
        ],
      ]),
      'external_id' => $this->row((string) $this->t('Account ID'), $this->text((string) $read['account']['external_id'])),
      'project' => $this->row((string) $this->t('Project'), $this->text((string) ($read['project']['name'] ?? ''))),
      'period' => $this->row((string) $this->t('Period'), $this->text(BillingSheetFormat::period($read['period_from'], $read['period_to']))),
      'rate' => $this->row((string) $this->t('Rate'), $this->text($rate === NULL ? '' : BillingSheetFormat::money($rate) . ' / h')),
      'reference' => $this->row((string) $this->t('Reference'), $this->text((string) $read['external_reference'])),
      'note' => $this->row((string) $this->t('Note'), $this->text((string) $read['note'])),
      'created' => $this->row((string) $this->t('Created'), $this->text($this->when($read['created'], $read['created_by']))),
      'billed' => $this->row((string) $this->t('Billed'), $this->text($this->when($read['billed'], $read['billed_by']))),
    ];
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:inspector',
      '#props' => ['surface' => TRUE, 'label' => $heading],
      '#slots' => ['rows' => $this->propertiesBlock($rows, $heading)],
    ];
  }

  /**
   * A day and the person, or '' when it has not happened.
   *
   * @param int|null $time
   *   The time.
   * @param array{uid: int, name: string}|null $who
   *   The person.
   */
  private function when(?int $time, ?array $who): string {
    return $time === NULL ? '' : implode(', ', array_filter([$this->dates->date($time), $who['name'] ?? '']));
  }

}
