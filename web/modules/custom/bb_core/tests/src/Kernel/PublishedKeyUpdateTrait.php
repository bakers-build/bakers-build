<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\FieldableEntityInterface;

/**
 * Proves a database update that turns an on/off field into the published key.
 */
trait PublishedKeyUpdateTrait {

  /**
   * Runs the update twice on the old schema; on, off and no value survive.
   *
   * @param string $type
   *   The entity type ID.
   * @param string $field
   *   The on/off field.
   * @param array<int> $ids
   *   Three entities, to store as on, off and without a value.
   * @param \Closure(): void $update
   *   Runs the update hook.
   */
  protected function assertPublishedKeyUpdate(string $type, string $field, array $ids, \Closure $update): void {
    self::assertCount(3, $ids);
    $this->restoreOptionalSwitch($type, $field);
    $database = $this->container->get('database');
    $stored = array_combine($ids, [1, 0, NULL]);
    foreach ($stored as $id => $value) {
      $database->update($type)->fields([$field => $value])->condition('id', $id)->execute();
    }
    $read = static fn (): array => $database->select($type, 't')->fields('t', ['id', $field])
      ->condition('id', $ids, 'IN')->execute()->fetchAllKeyed();
    self::assertNull($read()[$ids[2]], 'The old column accepts no value.');

    $manager = $this->container->get('entity.definition_update_manager');
    $storage = $this->container->get('entity_type.manager')->getStorage($type);
    foreach ([1, 2] as $run) {
      $update();
      self::assertEquals(array_combine($ids, [1, 0, 0]), $read(), "Run $run");
      self::assertArrayNotHasKey($type, $manager->getChangeList(), "Run $run");
    }

    $storage->resetCache();
    foreach (array_combine($ids, [TRUE, FALSE, FALSE]) as $id => $on) {
      $entity = $storage->load($id);
      self::assertInstanceOf(FieldableEntityInterface::class, $entity);
      self::assertInstanceOf(EntityPublishedInterface::class, $entity);
      self::assertSame($on, $entity->isPublished());
      self::assertSame('1', (string) (int) $entity->setPublished()->get($field)->value);
      self::assertSame('0', (string) (int) $entity->setUnpublished()->get($field)->value);
    }
  }

  /**
   * Takes the installed schema back to a field that is no entity key.
   */
  private function restoreOptionalSwitch(string $type, string $field): void {
    $manager = $this->container->get('entity.definition_update_manager');
    $definition = $manager->getEntityType($type);
    self::assertNotNull($definition);
    $keys = $definition->getKeys();
    unset($keys['published']);
    $definition->set('entity_keys', $keys);
    $this->container->get('entity.last_installed_schema.repository')->setLastInstalledDefinition($definition);

    $schema = $this->container->get('database')->schema();
    $store = $this->container->get('keyvalue')->get('entity.storage_schema.sql');
    $entity_schema = $store->get("$type.entity_schema_data");
    foreach ($entity_schema[$type]['indexes'] ?? [] as $name => $columns) {
      if (in_array($field, $columns, TRUE)) {
        $schema->dropIndex($type, $name);
        unset($entity_schema[$type]['indexes'][$name]);
      }
    }
    $store->set("$type.entity_schema_data", $entity_schema);
    $field_schema = $store->get("$type.field_schema_data.$field");
    $field_schema[$type]['fields'][$field]['not null'] = FALSE;
    $schema->changeField($type, $field, $field, $field_schema[$type]['fields'][$field]);
    $store->set("$type.field_schema_data.$field", $field_schema);
  }

}
