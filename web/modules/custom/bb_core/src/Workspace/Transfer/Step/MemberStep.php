<?php

declare(strict_types=1);

namespace Drupal\bb_core\Workspace\Transfer\Step;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Workspace\Transfer\TransferContext;
use Drupal\bb_core\Workspace\Transfer\TransferInventory;
use Drupal\bb_core\Workspace\Transfer\WorkspaceTransferStepInterface;
use Drupal\bb_core\Workspace\WorkspaceProvisioner;
use Drupal\og\OgMembershipInterface;
use Drupal\og\OgRoleInterface;
use Drupal\user\UserInterface;

/**
 * Gives every active source member a seat in the target.
 *
 * A missing member joins with their source rank; a present one keeps the
 * higher of both ranks. Source memberships stay; deleting the source
 * removes them.
 */
final class MemberStep implements WorkspaceTransferStepInterface {

  use StringTranslationTrait;

  /**
   * Workspace ranks, lowest first; no role is the plain member rank.
   */
  private const array RANKS = [
    'bb_workspace-bb_workspace-guest',
    WorkspaceProvisioner::WORKSPACE_MEMBER_ROLE,
    'bb_workspace-bb_workspace-contributor',
    WorkspaceProvisioner::WORKSPACE_LEAD_ROLE,
  ];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly WorkspaceProvisioner $provisioner,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function inventory(BbWorkspaceInterface $source, BbWorkspaceInterface $target): TransferInventory {
    [$joining, $raised, $blocked] = $this->plan($source, $target);
    $inventory = (new TransferInventory())
      ->count((string) $this->t('Members joining the target'), count($joining))
      ->count((string) $this->t('Member ranks raised or seats activated'), count($raised));
    foreach ($blocked as $membership) {
      $inventory->warn($this->t('%name is blocked in the target workspace and stays blocked.', [
        '%name' => $membership->getOwner()?->getDisplayName() ?? $membership->getOwnerId(),
      ]));
    }
    return $inventory;
  }

  /**
   * {@inheritdoc}
   */
  public function apply(TransferContext $context): void {
    [$joining, $raised] = $this->plan($context->source, $context->target);
    foreach ($joining as [$membership, $role]) {
      $account = $membership->getOwner();
      if ($account instanceof UserInterface) {
        $this->provisioner->addMembership($account, $context->target, $role);
      }
    }
    $roles = $this->entityTypeManager->getStorage('og_role');
    foreach ($raised as [$membership, $role]) {
      $loaded = $roles->load($role);
      assert($loaded instanceof OgRoleInterface);
      $membership->setRoles($loaded->getName() === 'member' ? [] : [$loaded])
        ->setState(OgMembershipInterface::STATE_ACTIVE)
        ->save();
    }
  }

  /**
   * Who joins the target, whose target seat is raised, and who stays blocked.
   *
   * A pending target seat counts as raised: it is activated with the higher
   * of both ranks. A blocked one is left as the target's lead decided.
   *
   * @return array{0: list<array{0: \Drupal\og\OgMembershipInterface, 1: string}>, 1: list<array{0: \Drupal\og\OgMembershipInterface, 1: string}>, 2: list<\Drupal\og\OgMembershipInterface>}
   *   Source memberships to copy and target memberships to raise, each with
   *   the role id to write, then the blocked target memberships.
   */
  private function plan(BbWorkspaceInterface $source, BbWorkspaceInterface $target): array {
    $present = [];
    foreach ($this->memberships($target, NULL) as $membership) {
      $present[(int) $membership->getOwnerId()] = $membership;
    }
    $joining = $raised = $blocked = [];
    foreach ($this->memberships($source, OgMembershipInterface::STATE_ACTIVE) as $membership) {
      $role = $this->rank($membership);
      $existing = $present[(int) $membership->getOwnerId()] ?? NULL;
      if ($existing === NULL) {
        $joining[] = [$membership, $role];
        continue;
      }
      if ($existing->getState() === OgMembershipInterface::STATE_BLOCKED) {
        $blocked[] = $existing;
        continue;
      }
      $higher = array_search($role, self::RANKS, TRUE) > array_search($this->rank($existing), self::RANKS, TRUE);
      if ($higher || $existing->getState() === OgMembershipInterface::STATE_PENDING) {
        $raised[] = [$existing, $higher ? $role : $this->rank($existing)];
      }
    }
    return [$joining, $raised, $blocked];
  }

  /**
   * The highest workspace rank a membership carries.
   */
  private function rank(OgMembershipInterface $membership): string {
    // The implicit member role may be listed beside a guest rank.
    $ids = array_diff($membership->getRolesIds(), [WorkspaceProvisioner::WORKSPACE_MEMBER_ROLE]);
    $ranks = array_filter(array_map(fn($id) => array_search($id, self::RANKS, TRUE), $ids), 'is_int');
    return self::RANKS[$ranks === [] ? 1 : max($ranks)];
  }

  /**
   * The workspace memberships of a workspace, optionally of one state.
   *
   * @return list<\Drupal\og\OgMembershipInterface>
   *   The memberships.
   */
  private function memberships(BbWorkspaceInterface $workspace, ?string $state): array {
    $properties = ['entity_type' => 'bb_workspace', 'entity_id' => (string) $workspace->id()];
    if ($state !== NULL) {
      $properties['state'] = $state;
    }
    $memberships = $this->entityTypeManager->getStorage('og_membership')->loadByProperties($properties);
    return array_values(array_filter($memberships, fn($membership) => $membership instanceof OgMembershipInterface));
  }

}
