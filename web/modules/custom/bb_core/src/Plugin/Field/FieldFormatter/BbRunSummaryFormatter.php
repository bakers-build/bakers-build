<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Field\FieldFormatter;

use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Field\RunSummaryItemList;
use Drupal\bb_core\Run\TicketRunSummary;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A ticket's runs: how many, and the state and time of the newest.
 */
#[FieldFormatter(
  id: 'bb_run_summary',
  label: new TranslatableMarkup('Run summary'),
  field_types: ['integer'],
)]
final class BbRunSummaryFormatter extends FormatterBase {

  /**
   * Computes the summary.
   */
  protected TicketRunSummary $runSummary;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->runSummary = $container->get('bb_core.ticket_run_summary');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * Computes the run counts of every ticket on the page in one query, so a
   * Views table reads them instead of querying per row.
   */
  public function prepareView(array $entities_items): void {
    $entities = [];
    foreach ($entities_items as $items) {
      $entity = $items->getEntity();
      if (!$entity->isNew()) {
        $entities[$entity->id()] = $entity;
      }
    }
    $name = $this->fieldDefinition->getName();
    foreach (RunSummaryItemList::valuesFor($entities, $name) as $id => $value) {
      $entities[$id]->get($name)->setValue($value);
    }
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int, array<string, mixed>>
   *   The summary badge, or nothing without runs.
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    if ($items->isEmpty()) {
      return [];
    }
    $summary = $this->runSummary->forTicket($items->getEntity()->id());
    return $summary !== NULL && $summary->count > 0 ? [0 => $summary->build()] : [];
  }

}
