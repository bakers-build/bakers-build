<?php

declare(strict_types=1);

namespace Drupal\bb_core\Entity;

use Drupal\Core\Session\AccountInterface;

/**
 * Defines the interface for bakers.build project entities.
 *
 * A project belongs to a group and to any number of teams, and encapsulates
 * the source repositories and the coder configuration. It has no membership of
 * its own; visibility comes from its teams. A project with no team is private
 * to its owner.
 */
interface BbProjectInterface extends BbContentEntityInterface {

  /**
   * Returns the identifier prefix used to build new ticket identifiers.
   *
   * @return string
   *   The uppercase identifier prefix, e.g. "BB".
   */
  public function getKey(): string;

  /**
   * Returns the human-readable name of this project.
   *
   * @return string
   *   The project name.
   */
  public function getName(): string;

  /**
   * Sets the human-readable name of this project.
   *
   * @param string $name
   *   The name to assign.
   *
   * @return static
   */
  public function setName(string $name): static;

  /**
   * Returns the entity ID of the owning group, or NULL if not set.
   *
   * @return int|null
   *   The group entity ID, or NULL.
   */
  public function getGroupId(): ?int;

  /**
   * Returns the loaded group entity for this project, or NULL if absent.
   *
   * @return \Drupal\bb_core\Entity\BbGroupInterface|null
   *   The group entity, or NULL.
   */
  public function getGroup(): ?BbGroupInterface;

  /**
   * Returns the teams this project belongs to.
   *
   * The list is the stored side of the relationship; the inverse — a team's
   * projects — is computed from it.
   *
   * @return array<\Drupal\bb_core\Entity\BbTeamInterface>
   *   The referenced teams, in field order; empty for a private project.
   */
  public function getTeams(): array;

  /**
   * Returns whether this project is private.
   *
   * A private project names no team, so only its owner reads it.
   *
   * @return bool
   *   TRUE when the project has no team.
   */
  public function isPrivate(): bool;

  /**
   * Returns whether this project is private to someone other than the account.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The reading account.
   *
   * @return bool
   *   TRUE when the project has no team and another user owns it.
   */
  public function isPrivateFrom(AccountInterface $account): bool;

  /**
   * Draws and reserves the next running ticket number for this project.
   *
   * Reads `next_number` under a `FOR UPDATE` row lock and bumps the stored
   * counter by one, so concurrent allocations stay distinct and gapless. The
   * counter only ever increments — deleted tickets never lower it, so numbers
   * are never reused.
   *
   * @return int
   *   The reserved number (>= 1), to be frozen into the ticket.
   */
  public function allocateNextNumber(): int;

  /**
   * Reserves a given ticket number, as an import keeps its source number.
   *
   * Under the same row lock as allocateNextNumber(), raises `next_number` to
   * at least the number plus one.
   *
   * @param int $number
   *   The number, 1 or more.
   *
   * @throws \InvalidArgumentException
   *   When the number is below 1 or a ticket of the project holds it; the
   *   message names that ticket.
   */
  public function claimNumber(int $number): void;

}
