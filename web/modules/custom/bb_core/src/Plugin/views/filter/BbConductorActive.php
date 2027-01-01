<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\views\filter;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_core\Conductor\ConductorActivity;
use Drupal\views\Attribute\ViewsFilter;
use Drupal\views\Plugin\views\filter\BooleanOperator;
use Drupal\views\Plugin\views\query\Sql;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The active flag of a runner; "yes" also leaves out disabled machines.
 *
 * ConductorDeactivationHooks invalidates bb_conductor_list for a switch.
 */
#[ViewsFilter('bb_conductor_active')]
final class BbConductorActive extends BooleanOperator {

  /**
   * Reads the disabled machines.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function query(): void {
    parent::query();
    $disabled = $this->value ? ConductorActivity::disabledMachineIds($this->entityTypeManager) : [];
    if ($disabled === [] || !$this->query instanceof Sql) {
      return;
    }
    $machine = "$this->tableAlias.machine";
    $this->query->addWhereExpression(
      $this->options['group'],
      "$machine IS NULL OR $machine NOT IN (:bb_disabled_machines[])",
      [':bb_disabled_machines[]' => $disabled],
    );
  }

}
