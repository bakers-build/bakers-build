<?php

declare(strict_types=1);

namespace Drupal\bb_core\Ticket;

use Drupal\bb_core\Access\BbRankEntityFence;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbTerm;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\user\UserInterface;

/**
 * Finds what ticket input names: tickets, terms, projects, people.
 *
 * Internal to TicketWriter, which makes the acting user the current one first;
 * the scoped queries here follow the current user only.
 */
final class TicketReferences {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly BbRankEntityFence $fence,
  ) {}

  /**
   * The readable ticket, with fields given only when all are editable.
   *
   * @param string $ref
   *   Identifier or UUID.
   * @param \Drupal\Core\Session\AccountInterface $as
   *   Whose rights decide.
   * @param array<string> $fields
   *   Fields the caller writes; none asks for read access only.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  public function ticket(string $ref, AccountInterface $as, array $fields = []): BbTicketInterface {
    $storage = $this->entityTypeManager->getStorage('bb_ticket');
    // The scoped query is the read boundary JSON:API collections use too.
    $ids = $storage->getQuery()->accessCheck(TRUE)->condition(Uuid::isValid($ref) ? 'uuid' : 'identifier', $ref)->range(0, 1)->execute();
    $ticket = $ids ? $storage->load(reset($ids)) : NULL;
    if (!$ticket instanceof BbTicketInterface || !$ticket->access('view', $as)) {
      throw new TicketInputException(sprintf('Ticket %s does not exist or is not readable.', $ref));
    }
    $writable = !$fields || $ticket->access('update', $as);
    foreach ($fields as $field) {
      $writable = $writable && $ticket->get($field)->access('edit', $as);
    }
    if (!$writable) {
      throw new TicketInputException(sprintf('You may not change %s of ticket %s.', implode(', ', $fields), $ref));
    }
    return $ticket;
  }

  /**
   * The term of this vocabulary and name in the workspace, created if missing.
   *
   * Server side of the CLI's `*_names` flags: scoped to the workspace and
   * created there on first use when the user may create terms.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  public function term(?BbWorkspaceInterface $workspace, string $vid, string $name, AccountInterface $as): ContentEntityInterface {
    // Renamed to ship; refused so first use cannot recreate the old term.
    $retired = ['type' => 'deployment', 'recipe' => 'deploy-and-release'][$vid] ?? NULL;
    if ($retired !== NULL && BbTerm::keyOf($name) === BbTerm::keyOf($retired)) {
      throw new TicketInputException(sprintf('The %s %s is now ship.', $vid, $retired));
    }
    $storage = $this->entityTypeManager->getStorage('bb_term');
    $ids = $this->termIds($workspace, $vid, 'name', [$name]);
    if (!$ids && $vid === 'label') {
      // A renamed label keeps the key its old name maps to; reuse it.
      $ids = $this->termIds($workspace, $vid, 'key', [BbTerm::keyOf($name)]);
    }
    if ($ids) {
      $term = $storage->load(reset($ids));
      assert($term instanceof ContentEntityInterface);
      return $term;
    }
    if ($workspace === NULL || !$this->entityTypeManager->getAccessControlHandler('bb_term')->createAccess($vid, $as)) {
      throw new TicketInputException(sprintf('The %s %s does not exist and you may not create it.', $vid, $name));
    }
    $term = $storage->create(['vid' => $vid, 'name' => $name, 'workspace_id' => $workspace->id()]);
    assert($term instanceof ContentEntityInterface);
    TicketWriter::assertValid($term);
    $term->save();
    return $term;
  }

  /**
   * The readable project of this key or UUID.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  public function project(string $ref, AccountInterface $as): BbProjectInterface {
    $found = $this->entityTypeManager->getStorage('bb_project')->loadByProperties([Uuid::isValid($ref) ? 'uuid' : 'key' => $ref]);
    $project = reset($found);
    if (!$project instanceof BbProjectInterface || !$project->access('view', $as)) {
      throw new TicketInputException(sprintf('Project %s does not exist or is not readable.', $ref));
    }
    return $project;
  }

  /**
   * The readable project of this key or UUID the user may create tickets in.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  public function creatableProject(string $ref, AccountInterface $as): BbProjectInterface {
    $project = $this->project($ref, $as);
    if (!$this->fence->mayCreateIn($as, 'bb_ticket', $project)) {
      throw new TicketInputException(sprintf('You may not create tickets in project %s: you lack the create-ticket right there.', $project->getKey()));
    }
    return $project;
  }

  /**
   * The ids of the readable tickets with these identifiers or UUIDs.
   *
   * @param array<string> $refs
   *   Ticket identifiers or UUIDs.
   *
   * @return array<int|string>
   *   Ticket ids; unknown values match nothing.
   */
  public function ticketIds(array $refs): array {
    if (!$refs) {
      return [];
    }
    $query = $this->entityTypeManager->getStorage('bb_ticket')->getQuery()->accessCheck(TRUE);
    $uuids = array_filter($refs, Uuid::isValid(...));
    $match = $query->orConditionGroup();
    foreach (array_filter(['uuid' => $uuids, 'identifier' => array_diff($refs, $uuids)]) as $field => $values) {
      $match->condition($field, array_values($values), 'IN');
    }
    return array_values($query->condition($match)->execute());
  }

  /**
   * The ids of the ticket's project entities with these names or UUIDs.
   *
   * @param string $type
   *   Either bb_environment or bb_milestone.
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket whose project the names resolve in.
   * @param array<string> $values
   *   Names or UUIDs.
   *
   * @return array<string>
   *   Ids, in input order; unknown values match none.
   */
  public function projectIds(string $type, BbTicketInterface $ticket, array $values): array {
    $storage = $this->entityTypeManager->getStorage($type);
    $ids = [];
    foreach ($values as $value) {
      $found = $storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('project_id', $ticket->get('project_id')->target_id)
        ->condition(Uuid::isValid($value) ? 'uuid' : 'name', $value)
        ->range(0, 1)
        ->execute();
      if ($found) {
        $ids[] = (string) reset($found);
      }
    }
    return $ids;
  }

  /**
   * The ids of existing terms of the workspace vocabulary.
   *
   * @param \Drupal\bb_core\Entity\BbWorkspaceInterface|null $workspace
   *   The workspace; none matches nothing.
   * @param string $vid
   *   The vocabulary.
   * @param string $field
   *   Either `name` or `key`.
   * @param array<string> $values
   *   Names or keys, matched as the field compares them.
   *
   * @return array<int|string>
   *   The matching term ids.
   */
  public function termIds(?BbWorkspaceInterface $workspace, string $vid, string $field, array $values): array {
    return $workspace === NULL || !$values ? [] : $this->entityTypeManager->getStorage('bb_term')->getQuery()->accessCheck(TRUE)
      ->condition('vid', $vid)
      ->condition($field, $values, 'IN')
      ->condition('workspace_id', $workspace->id())
      ->execute();
  }

  /**
   * The conductor's id; the ticket's constraints decide whether it fits.
   *
   * @throws \Drupal\bb_core\Ticket\TicketInputException
   */
  public function conductorId(string $uuid): int|string|null {
    $conductors = $this->entityTypeManager->getStorage('bb_conductor')->loadByProperties(['uuid' => $uuid]);
    if (!$conductors) {
      throw new TicketInputException(sprintf('Conductor %s does not exist.', $uuid));
    }
    return reset($conductors)->id();
  }

  /**
   * The active account with this UUID, if any.
   */
  public function activeAccount(string $uuid): ?UserInterface {
    $account = current($this->entityTypeManager->getStorage('user')->loadByProperties(['uuid' => $uuid, 'status' => 1]));
    return $account instanceof UserInterface ? $account : NULL;
  }

}
