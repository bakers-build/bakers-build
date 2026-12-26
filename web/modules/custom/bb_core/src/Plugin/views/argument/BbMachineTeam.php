<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\views\argument;

use Drupal\Core\Cache\Cache;
use Drupal\bb_core\Access\MachineVisibilityInterface;
use Drupal\views\Attribute\ViewsArgument;
use Drupal\views\Plugin\views\argument\ArgumentPluginBase;
use Drupal\views\Plugin\views\query\Sql;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Machines of the service accounts with a seat in the argument team.
 *
 * Only narrows: what the visitor may see stays with the query access.
 */
#[ViewsArgument(
  id: 'bb_machine_team',
)]
final class BbMachineTeam extends ArgumentPluginBase {

  /**
   * Knows the machines of a team's service accounts.
   */
  protected MachineVisibilityInterface $visibility;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = new static($configuration, $plugin_id, $plugin_definition);
    $instance->visibility = $container->get('bb_core.machine_visibility');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @param bool $group_by
   *   Unused: the parent's signature.
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  public function query($group_by = FALSE): void {
    // A team condition that cannot apply must not list every machine.
    if (!$this->query instanceof Sql) {
      throw new \LogicException('bb_machine_team needs the SQL query plugin.');
    }
    $this->ensureMyTable();
    $ids = $this->visibility->teamMachineIds((int) $this->argument);
    if ($ids === []) {
      $this->query->addWhereExpression('0', '1 = 0');
      return;
    }
    $this->query->addWhere('0', "$this->tableAlias.$this->realField", $ids, 'IN');
  }

  /**
   * {@inheritdoc}
   *
   * The query access behind the rows differs per visitor.
   */
  public function getCacheContexts(): array {
    return Cache::mergeContexts(parent::getCacheContexts(), ['user']);
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags(): array {
    return Cache::mergeTags(parent::getCacheTags(), ['og_membership_list']);
  }

}
