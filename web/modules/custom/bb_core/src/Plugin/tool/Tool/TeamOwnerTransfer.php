<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\bb_core\Entity\BbTeamInterface;
use Drupal\bb_core\Members\MemberItemBuilder;
use Drupal\bb_core\Members\OwnershipTransfer;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\og\Og;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Moves a team's ownership to one of its active members.
 */
#[Tool(
  id: 'bakers_team_owner_transfer',
  label: new TranslatableMarkup('Transfer team ownership'),
  description: new TranslatableMarkup("Makes an active member of a team its owner; the previous owner stays as lead. The team's owner or an administrator of its workspace may do this, for example to hand a team to a provisioner service account after adding it with bakers_team_member_add."),
  operation: ToolOperation::Write,
  destructive: FALSE,
  // Any workspace rank has it; OwnershipTransfer::mayTransfer() rules.
  permission: 'view bb_team',
  input_definitions: [
    'team' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Team'),
      description: new TranslatableMarkup('Team UUID.'),
      constraints: ['NotBlank' => []],
    ),
    'user' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('User'),
      description: new TranslatableMarkup('The new owner: user UUID or username. Must be an active member of the team.'),
      constraints: ['NotBlank' => []],
    ),
  ],
  output_definitions: [
    'team' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Team'),
      description: new TranslatableMarkup('The team UUID.'),
    ),
    'owner' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Owner'),
      description: new TranslatableMarkup('The new owner UUID.'),
    ),
    'previous_owner' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Previous owner'),
      description: new TranslatableMarkup('The previous owner UUID, or null without one.'),
      nullable: TRUE,
    ),
  ],
)]
final class TeamOwnerTransfer extends ToolBase {

  use TicketInputTrait;

  /**
   * The role the previous owner keeps, as in the members form.
   */
  private const string PREVIOUS_OWNER_ROLE = 'lead';

  /**
   * Who may transfer, and the transfer itself.
   */
  protected OwnershipTransfer $ownershipTransfer;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->ownershipTransfer = $container->get('bb_core.ownership_transfer');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $teams = $this->entities()->getStorage('bb_team')->loadByProperties(['uuid' => (string) $values['team']]);
    $team = reset($teams);
    $user = $this->userOf((string) $values['user']);
    // One refusal for every case, so the tool never tells what exists.
    if (!$team instanceof BbTeamInterface || !$team instanceof EntityOwnerInterface || $user === NULL
      || !$this->ownershipTransfer->mayTransfer($team, $this->currentUser)
      || Og::getMembership($team, $user) === NULL) {
      throw new \InvalidArgumentException(sprintf('Team %s does not exist or you may not transfer its ownership to that account.', $values['team']));
    }
    $previous = $team->getOwner();
    $this->ownershipTransfer->transfer($team, (int) $user->id(), MemberItemBuilder::assignableRoles($team), self::PREVIOUS_OWNER_ROLE);
    return ExecutableResult::success(new TranslatableMarkup('Team ownership transferred.'), [
      'team' => $team->uuid(),
      'owner' => $user->uuid(),
      'previous_owner' => $previous?->uuid(),
    ]);
  }

  /**
   * The active account with this UUID or username, if any.
   */
  private function userOf(string $id): ?UserInterface {
    return $this->activeAccount($id)
      ?? (current($this->entities()->getStorage('user')->loadByProperties(['name' => $id, 'status' => 1])) ?: NULL);
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // Access depends on the team; doExecute() checks it.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
