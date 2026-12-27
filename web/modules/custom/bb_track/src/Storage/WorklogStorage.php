<?php

declare(strict_types=1);

namespace Drupal\bb_track\Storage;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_track\Entity\Worklog;
use Drupal\Core\Entity\EntityTypeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\bb_track\WorklogChanges;
use Drupal\bb_track\Proposals;
use Drupal\bb_track\WorklogIntegrity;
use Drupal\bb_track\WorkTimeMutation;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;

/**
 * Every worklog writer participates in owner-scoped serialization.
 */
final class WorklogStorage extends SqlContentEntityStorage {

  /**
   * Checked application service.
   */
  protected WorkTimeMutation $mutation;

  /**
   * Checked application service.
   */
  protected WorklogIntegrity $integrity;

  /**
   * Closes proposals without entries.
   */
  protected Proposals $proposals;

  /**
   * Audits changes by someone other than the author.
   */
  protected WorklogChanges $changes;

  /**
   * The acting account.
   */
  protected AccountInterface $currentUser;

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    $instance = parent::createInstance($container, $entity_type);
    $instance->mutation = $container->get('bb_track.mutation');
    $instance->integrity = $container->get('bb_track.integrity');
    $instance->proposals = $container->get('bb_track.proposals');
    $instance->changes = $container->get('bb_track.worklog_changes');
    $instance->currentUser = $container->get('current_user');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function save($entity) {
    assert($entity instanceof Worklog);
    return $this->mutation->run('owner:' . $entity->getOwnerId(), function () use ($entity) {
      $original = $entity->isNew() ? NULL : $this->loadUnchanged($entity->id());
      assert($original instanceof Worklog || $original === NULL);
      if ($entity->expectedVersion !== NULL && (!$original || $original->version() !== $entity->expectedVersion)) {
        throw new EntityStorageException('This entry changed. Refresh before saving.');
      }
      $this->guardProjectMove($entity, $original);
      $this->integrity->guardWorklog($entity, $original, FALSE);
      $result = parent::save($entity);
      if ($original) {
        $this->changes->record($entity, $original);
      }
      return $result;
    });
  }

  /**
   * A lead corrects a member's entry, never moves it; system writes may.
   */
  private function guardProjectMove(Worklog $entity, ?Worklog $original): void {
    $actor = (int) $this->currentUser->id();
    if ($original && $actor !== 0 && $actor !== (int) $entity->getOwnerId()
      && $entity->get('project_id')->target_id != $original->get('project_id')->target_id) {
      throw new \DomainException('Only the owner may move an entry to another project.');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function delete(array $entities): void {
    $owners = array_unique(array_map(static fn($entry) => (int) $entry->getOwnerId(), $entities));
    sort($owners);
    $remove = function () use ($entities): void {
      $persisted = [];
      foreach ($entities as $entity) {
        assert($entity instanceof Worklog);
        $original = $this->loadUnchanged($entity->id());
        assert($original instanceof Worklog || $original === NULL);
        if (!$original || ($entity->expectedVersion !== NULL && $original->version() !== $entity->expectedVersion)) {
          throw new EntityStorageException('This entry changed. Refresh before deleting.');
        }
        $this->integrity->guardWorklog($entity, $original, TRUE);
        $persisted[] = $original;
      }
      $remove = [];
      foreach ($persisted as $entity) {
        if (!$entity->get('source_keys')->isEmpty()) {
          $entity->set('voided', TRUE);
          parent::save($entity);
          continue;
        }
        $remove[] = $entity;
      }
      parent::delete($remove);
      $this->closeProposals($persisted);
      $this->changes->deleteFor(array_map(static fn($entity) => $entity->id(), $remove));
    };
    foreach (array_reverse($owners) as $owner) {
      $inner = $remove;
      $remove = fn() => $this->mutation->run('owner:' . $owner, $inner);
    }
    $remove();
  }

  /**
   * Closes the owner's proposals that lost their last proposed entry.
   *
   * @param list<\Drupal\bb_track\Entity\Worklog> $deleted
   *   The deleted entries.
   */
  private function closeProposals(array $deleted): void {
    $actor = (int) $this->currentUser->id();
    $proposed = array_filter($deleted, static fn (Worklog $entry): bool => $entry->get('state')->value === 'proposed' && (int) $entry->getOwnerId() === $actor);
    foreach (Proposals::submissionIds(array_values($proposed)) as $id) {
      $this->proposals->close($id);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function restore(EntityInterface $entity): never {
    throw new EntityStorageException('Restore cannot bypass personal time operations.');
  }

}
