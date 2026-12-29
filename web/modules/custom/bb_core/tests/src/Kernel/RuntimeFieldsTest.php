<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The update adds the executor and runtime fields; what exists reads empty.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class RuntimeFieldsTest extends ClaimKernelTestBase {

  private const FIELDS = [
    ['bb_conductor', 'executor'],
    ['bb_run', 'executor'],
    ['bb_run', 'runtime'],
  ];

  /**
   * Runners and runs from before the update have no value, not a guess.
   */
  public function testUpdateAddsEmptyFields(): void {
    $run = $this->seedRun($this->seedAssignedTicket('working', 'before'), 'working', 'done');
    $rows = ['bb_conductor' => $this->conductor->id(), 'bb_run' => $run->id()];
    $updates = $this->container->get('entity.definition_update_manager');
    foreach (self::FIELDS as [$type, $field]) {
      $definition = $updates->getFieldStorageDefinition($field, $type);
      self::assertNotNull($definition, "$type.$field");
      $updates->uninstallFieldStorageDefinition($definition);
    }

    $this->container->get('module_handler')->loadInclude('bb_core', 'install');
    bb_core_update_11019();
    // A second run finds the storages and changes nothing.
    bb_core_update_11019();

    foreach (self::FIELDS as [$type, $field]) {
      self::assertNotNull($updates->getFieldStorageDefinition($field, $type), "$type.$field");
      $storage = $this->container->get('entity_type.manager')->getStorage($type);
      $entity = $storage->loadUnchanged($rows[$type]);
      self::assertInstanceOf(ContentEntityInterface::class, $entity);
      self::assertNull($entity->get($field)->value, "$type.$field");
      $entity->set($field, 'acme-term')->save();
      $saved = $storage->loadUnchanged($rows[$type]);
      self::assertInstanceOf(ContentEntityInterface::class, $saved);
      self::assertSame('acme-term', $saved->get($field)->value, "$type.$field");
    }
  }

}
